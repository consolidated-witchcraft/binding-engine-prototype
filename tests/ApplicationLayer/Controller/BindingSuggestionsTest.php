<?php

declare(strict_types=1);

use App\Kernel;
use App\Wiki\Application\BindingSuggestionProviderInterface;
use App\Wiki\Application\EditInput;
use App\Wiki\Application\WikiService;
use App\Wiki\Infrastructure\OpenAiBindingSuggestionProvider;
use App\Wiki\Infrastructure\VocabularyProvider;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Security\Core\User\InMemoryUser;

it('previews and applies selected AI suggestions without altering published conflicts', function (): void {
    $root = dirname(__DIR__, 3);
    $filesystem = new Filesystem();
    $directory = sys_get_temp_dir() . '/wiki-binding-test-' . bin2hex(random_bytes(10));
    $manifest = $directory . '/vocabulary.active.json';
    $sourceFile = $directory . '/source.json';
    $publisher = new VocabularyProvider(new ArrayAdapter(), $manifest);
    $originalProvider = new VocabularyProvider(new ArrayAdapter(), $root . '/config/vocabulary.active.json');
    $originalRevision = $originalProvider->snapshot()->revision;
    $seed = $root . '/config/vocabularies/' . $originalRevision . '.json';
    $initial = $publisher->activate($seed);
    $definition = json_decode($filesystem->readFile($seed), true, flags: JSON_THROW_ON_ERROR);
    $previousServer = $_SERVER['WIKI_VOCABULARY_MANIFEST'] ?? null;
    $previousEnv = $_ENV['WIKI_VOCABULARY_MANIFEST'] ?? null;
    $_SERVER['WIKI_VOCABULARY_MANIFEST'] = $_ENV['WIKI_VOCABULARY_MANIFEST'] = $manifest;

    try {
        $kernel = new Kernel('test', true);
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $connection = $container->get(EntityManagerInterface::class)->getConnection();
        expect($connection->getDatabase())->toBe('wiki_test');
        $connection->executeStatement('TRUNCATE wiki_review, wiki_revision, wiki_article RESTART IDENTITY');
        $wiki = $container->get(WikiService::class);
        $wiki->seed();
        $original = $wiki->edit('source-first-edition')['revision'];
        $wiki->save('source-first-edition', new EditInput(
            str_replace('type: issued_year', 'type: title_page_year', $original->markdown),
            $original->id(),
            'publish',
        ), 'editor');

        $fake = new class implements BindingSuggestionProviderInterface {
            public int $calls = 0;

            public function suggest(array $context): array
            {
                $this->calls++;

                return [
                    ['segment' => 0, 'quote' => 'John Murray first edition', 'kind' => 'mention',
                        'node' => 'murray-first-edition'],
                    ['segment' => 0, 'quote' => 'issued in 1818', 'kind' => 'relationship',
                        'subject' => 'murray-first-edition', 'predicate' => 'issued_year', 'object' => 'year-1818'],
                ];
            }
        };
        $container->set(OpenAiBindingSuggestionProvider::class, $fake);

        $browser = new KernelBrowser($kernel);
        $browser->disableReboot();
        $hash = $_ENV['WIKI_EDITOR_HASH'] ?? $_SERVER['WIKI_EDITOR_HASH'] ?? getenv('WIKI_EDITOR_HASH');
        $browser->loginUser(new InMemoryUser('editor', $hash ?: null, ['ROLE_WIKI_EDITOR']));
        $browser->catchExceptions(false);
        $editor = $browser->request('GET', '/wiki/source-first-edition/edit');
        $generate = $editor->filter('[data-suggestions-action="generate"]');
        expect($generate->attr('type'))->toBe('button');
        expect($generate->filter('.wand-icon[aria-hidden="true"]')->count())->toBe(1);
        $source = 'The John Murray first edition was issued in 1818.';
        $preview = $editor->selectButton('Preview')->form(['markdown' => $source]);
        $editor = $browser->submit($preview);
        expect($fake->calls)->toBe(0);
        $payload = [...$editor->selectButton('Preview')->form()->getPhpValues(), 'action' => 'generate'];
        $generated = $browser->request('POST', $generate->attr('data-suggestions-url'), $payload);
        expect($browser->getResponse()->getStatusCode())->toBe(200);
        expect($generated->text())->toContain('Suggested bindings', 'New or changed', 'year-1817, year-1818');
        expect($generated->filter('.suggestion')->count())->toBe(2);
        expect($generated->filter('.editor-vocab code')->attr('title'))->toBe($initial->revision);

        $apply = $generated->filter('[data-suggestions-action="apply-suggestions"]');
        expect($apply->attr('type'))->toBe('button');
        $submitted = [...$generated->selectButton('Preview')->form()->getPhpValues(),
            'action' => 'apply-suggestions', 'selected_suggestions' => ['1']];
        $incompatible = $definition;
        foreach ($incompatible['bindingTypes'] as &$bindingType) {
            if ($bindingType['identifier'] === 'relationship') {
                $bindingType['attributes'][0]['allowedValues'] = ['born_in', 'written_by', 'published_in', 'title_page_year'];
            }
        }
        unset($bindingType);
        $filesystem->dumpFile($sourceFile, json_encode($incompatible, JSON_THROW_ON_ERROR));
        $publisher->activate($sourceFile);
        $rejected = $browser->request('POST', $apply->attr('data-suggestions-url'), $submitted);
        expect($browser->getResponse()->getStatusCode())->toBe(422);
        expect($rejected->text())->toContain('The active vocabulary no longer allows the suggestion');
        expect($rejected->filter('#markdown')->text(null, false))->toBe($source);
        expect($fake->calls)->toBe(1);

        $definition['version'] = '0.1.1';
        $filesystem->dumpFile($sourceFile, json_encode($definition, JSON_THROW_ON_ERROR));
        $publisher->activate($sourceFile);
        $applied = $browser->request('POST', $apply->attr('data-suggestions-url'), $submitted);
        expect($applied->text())->toContain('Selected bindings were revalidated against the active vocabulary');
        expect($applied->filter('#markdown')->text(null, false))
            ->toBe('The John Murray first edition was @relationship[type: issued_year, subject: murray-first-edition, object: year-1818](issued in 1818).');
        expect($fake->calls)->toBe(1);
        $browser->submit($applied->selectButton('Save draft')->form());
        expect($browser->getResponse()->getStatusCode())->toBe(303);
        expect($fake->calls)->toBe(1);
        $conflicts = $browser->request('GET', '/conflicts');
        expect($conflicts->text())->toContain('No current conflicts in published claims');

        $editor = $browser->request('GET', '/wiki/source-first-edition/edit');
        $browser->submit($editor->selectButton('Publish')->form());
        expect($browser->getResponse()->getStatusCode())->toBe(303);
        expect($fake->calls)->toBe(1);
    } finally {
        if ($previousServer === null) {
            unset($_SERVER['WIKI_VOCABULARY_MANIFEST']);
        } else {
            $_SERVER['WIKI_VOCABULARY_MANIFEST'] = $previousServer;
        }
        if ($previousEnv === null) {
            unset($_ENV['WIKI_VOCABULARY_MANIFEST']);
        } else {
            $_ENV['WIKI_VOCABULARY_MANIFEST'] = $previousEnv;
        }
        $filesystem->remove($directory);
    }
});
