<?php

declare(strict_types=1);

use App\Kernel;
use App\Wiki\Application\WikiService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

it('propagates a corrected source through both novels and retains review evidence', function (): void {
    $password = bin2hex(random_bytes(16));
    $hash = password_hash($password, PASSWORD_BCRYPT);
    $_ENV['WIKI_EDITOR_HASH'] = $_SERVER['WIKI_EDITOR_HASH'] = $hash;
    putenv('WIKI_EDITOR_HASH=' . $hash);
    $kernel = new Kernel('test', true);
    $kernel->boot();
    $container = $kernel->getContainer()->get('test.service_container');
    $entities = $container->get(EntityManagerInterface::class);
    $connection = $entities->getConnection();
    expect($connection->getDatabase())->toBe('wiki_test');
    $connection->executeStatement('TRUNCATE wiki_review, wiki_revision, wiki_article RESTART IDENTITY');
    $container->get(WikiService::class)->seed();

    $browser = new KernelBrowser($kernel);
    $browser->request('GET', '/wiki/northanger-abbey');
    expect($browser->getResponse()->getStatusCode())->toBe(200);
    expect($browser->getResponse()->getContent())->toContain('Under review');
    $conflicts = $browser->clickLink('Conflicts');
    expect($conflicts->filter('.conflict-card')->count())->toBe(1);
    expect($conflicts->filter('.conflict-card')->text())
        ->toContain('John Murray first edition', 'Year issued', 'Needs review', '1817', '1818');
    expect($conflicts->selectLink('Review edition claims')->count())->toBe(0);
    $evidence = $browser->click($conflicts->selectLink('Source note: First edition')->link());
    expect($evidence->filter('mark')->text())->toContain('type: issued_year', 'object: year-1818');
    $browser->request('GET', '/wiki/northanger-abbey');
    $graph = $browser->clickLink('Relationship graph');
    expect($graph->filter('h1')->text())->toBe('Northanger Abbey relationships');
    expect($graph->filter('.relationship-graph')->text())->toContain('written by', 'Jane Austen', 'published in');
    expect($graph->filter('.graph-context')->text())->toContain('1817', '1818', 'Competing claim');
    expect($graph->filter('.relationship-graph')->selectLink('Jane Austen')->link()->getUri())->toEndWith('/wiki/jane-austen/graph');
    $sourceGraph = $browser->request('GET', '/wiki/source-first-edition/graph');
    expect($sourceGraph->text())->toContain('Claims made on this page', 'issued year', '1818');

    $browser->request('GET', '/wiki/source-first-edition/edit');
    expect($browser->getResponse()->getStatusCode())->toBe(302);
    expect($browser->getResponse()->headers->get('Location'))->toEndWith('/login');

    $login = $browser->request('GET', '/login');
    $browser->submit($login->selectButton('Sign in')->form(['_username' => 'editor', '_password' => $password]));
    expect($browser->getResponse()->getStatusCode())->toBe(302);
    expect($browser->getResponse()->headers->get('Location'))->not->toEndWith('/login');
    $browser->catchExceptions(false);
    $crawler = $browser->request('GET', '/review/edition');
    $browser->submit($crawler->selectButton('Accept candidate')->form([
        'selected' => 'year-1817', 'note' => 'The Cambridge introduction identifies the issue year.',
    ]));
    expect($browser->getResponse()->getStatusCode())->toBe(303);

    $conflicts = $browser->request('GET', '/conflicts');
    expect($conflicts->filter('.conflict-selection')->text())->toBe('Accepted candidate');
    expect($conflicts->filter('.conflict-card')->text())->toContain('1817', '1818');
    expect($conflicts->selectLink('Review edition claims')->count())->toBe(1);

    foreach (['northanger-abbey', 'persuasion'] as $novel) {
        $browser->request('GET', '/wiki/' . $novel);
        expect($browser->getResponse()->getContent())->toContain('Accepted after review', '1818');
    }

    $crawler = $browser->request('GET', '/wiki/source-first-edition/edit');
    $original = $crawler->filter('#markdown')->text(null, false);
    $shifted = "An introductory café note.\n\n" . $original;
    $browser->submit($crawler->selectButton('Publish')->form(['markdown' => $shifted]));
    expect($browser->getResponse()->getStatusCode())->toBe(303);
    $page = $browser->request('GET', '/wiki/persuasion');
    expect($page->text())->toContain('Accepted after review');
    $source = $browser->click($page->filter('.slots')->selectLink('1818 · First-edition record')->link());
    expect($source->filter('mark')->text())->toContain('type: issued_year', 'object: year-1818');
    expect($source->filter('pre')->text())->toContain('café');

    $crawler = $browser->request('GET', '/wiki/source-first-edition/edit');
    $browser->submit($crawler->selectButton('Save draft')->form(['markdown' => '@invalid[example](Unsupported)']));
    expect($browser->getResponse()->getStatusCode())->toBe(303);
    $crawler = $browser->followRedirect();
    expect($crawler->text())->toContain('Draft', 'Check this submission');
    $browser->request('GET', '/wiki/persuasion');
    expect($browser->getResponse()->getContent())->toContain('Accepted after review');

    $crawler = $browser->request('GET', '/wiki/source-first-edition/edit');
    $updated = str_replace('type: issued_year', 'type: title_page_year', $shifted);
    $browser->submit($crawler->selectButton('Publish')->form(['markdown' => $updated]));
    expect($browser->getResponse()->getStatusCode())->toBe(303);

    foreach (['northanger-abbey', 'persuasion'] as $novel) {
        $page = $browser->request('GET', '/wiki/' . $novel);
        expect($page->filter('.slots dt')->each(static fn ($node) => $node->text()))
            ->toBe(['Year issued', 'Title page year']);
        expect($page->filter('.slots dd strong')->each(static fn ($node) => $node->text()))->toBe(['1817', '1818']);
        expect($page->text())->not->toContain('Under review');
    }

    $conflicts = $browser->request('GET', '/conflicts');
    expect($conflicts->text())->toContain('No current conflicts in published claims.');
    expect($conflicts->filter('.conflict-card')->count())->toBe(0);
    expect($conflicts->selectLink('See past decisions in the edition history')->count())->toBe(1);

    $graph = $browser->request('GET', '/wiki/persuasion/graph');
    expect($graph->filter('.graph-context')->text())->toContain('issued year', '1817', 'title page year', '1818');
    expect($graph->filter('.graph-context')->text())->not->toContain('Competing claim');
    $graphEvidence = $graph->filter('.graph-context')->selectLink('Source note: First edition')->link();
    $graphSource = $browser->click($graphEvidence);
    expect($graphSource->filter('mark')->text())->toContain('type: title_page_year');

    $link = $page->filter('.slots')->selectLink('1818 · First-edition record')->link();
    $evidence = $browser->click($link);
    expect($evidence->filter('mark')->text())->toContain('type: title_page_year', 'object: year-1818');
    expect($evidence->filter('pre')->text())->toContain('café');

    $history = $browser->request('GET', '/wiki/murray-first-edition/history');
    expect($history->text())->toContain('Reopened', 'The Cambridge introduction identifies the issue year.');
    $historicalEvidence = $browser->click($history->selectLink('1818 · revision 6')->link());
    expect($historicalEvidence->filter('mark')->text())->toContain('type: issued_year', 'object: year-1818');
    expect($historicalEvidence->filter('pre')->text())->not->toContain('café');

    $editor = $browser->request('GET', '/wiki/northanger-abbey/edit');
    $widget = $editor->filter('wiki-editor');
    $vocabulary = json_decode($widget->attr('data-vocabulary'), true, flags: JSON_THROW_ON_ERROR);
    expect($vocabulary['identifier'])->toBe('austen-wiki');
    expect($vocabulary['nodeTypes'])->toHaveKey('person');
    expect($vocabulary['relationshipTypes'])->toContain('written_by');
    expect($widget->filter('#binding-target option[value="jane-austen"]')->count())->toBe(1);
    $create = ['_token' => $widget->attr('data-create-token'), 'title' => 'Cassandra Austen',
        'slug' => 'cassandra-austen', 'type' => 'person'];

    $browser->catchExceptions(true);
    $browser->request('POST', '/editor/nodes', [...$create, '_token' => '']);
    expect($browser->getResponse()->getStatusCode())->toBe(403);
    $browser->request('POST', '/editor/nodes', [...$create, 'type' => 'unknown']);
    expect($browser->getResponse()->getStatusCode())->toBe(422);
    $browser->request('POST', '/editor/nodes', $create);
    expect($browser->getResponse()->getStatusCode())->toBe(201);
    $node = json_decode($browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($node)->toMatchArray(['slug' => 'cassandra-austen', 'draft' => true]);
    $browser->request('POST', '/editor/nodes', $create);
    expect($browser->getResponse()->getStatusCode())->toBe(409);
    $browser->request('GET', '/wiki/cassandra-austen');
    expect($browser->getResponse()->getStatusCode())->toBe(404);
    $browser->request('GET', '/');
    expect($browser->getResponse()->getContent())->not->toContain('Cassandra Austen');
    $editor = $browser->request('GET', '/wiki/northanger-abbey/edit');
    expect($editor->filter('#binding-target option[value="cassandra-austen"]')->text())->toContain('draft');
    $markdown = $editor->filter('#markdown')->text(null, false);
    $browser->submit($editor->selectButton('Publish')->form([
        'markdown' => $markdown . "\n@person[cassandra-austen](Cassandra Austen)\n",
    ]));
    expect($browser->getResponse()->getStatusCode())->toBe(303);
    $browser->request('GET', '/wiki/northanger-abbey');
    expect($browser->getResponse()->getContent())->toContain('Cassandra Austen');
});
