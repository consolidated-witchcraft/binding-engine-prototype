<?php

declare(strict_types=1);

use App\Kernel;
use App\Wiki\Application\CreateNodeInput;
use App\Wiki\Application\EditInput;
use App\Wiki\Application\WikiService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

it('queries published nodes and their evidence without exposing drafts', function (): void {
    $kernel = new Kernel('test', true);
    $kernel->boot();
    $container = $kernel->getContainer()->get('test.service_container');
    $connection = $container->get(EntityManagerInterface::class)->getConnection();
    expect($connection->getDatabase())->toBe('wiki_test');
    $connection->executeStatement('TRUNCATE wiki_review, wiki_revision, wiki_article RESTART IDENTITY');

    $wiki = $container->get(WikiService::class);
    $wiki->seed();
    $wiki->createNode(new CreateNodeInput('Private Draft', 'private-draft', 'person'), 'editor');
    $article = $wiki->edit('northanger-abbey');
    $wiki->save('northanger-abbey', new EditInput(
        $article['revision']->markdown . "\n@relationship[type: written_by, subject: northanger-abbey, object: private-draft](private draft)",
        $article['revision']->id(),
        'draft',
    ), 'editor');

    $query = <<<'GRAPHQL'
        query Graph($edition: String!, $year: String!, $draft: String!) {
          edition: semanticNode(identifier: $edition) {
            identifier label kind articleUrl
            incoming { subject predicate object evidence { article revision start end url } }
            outgoing { predicate object }
          }
          year: semanticNode(identifier: $year) {
            identifier label kind articleUrl
            incoming { subject predicate object }
            outgoing { predicate }
          }
          draft: semanticNode(identifier: $draft) { identifier }
          missing: semanticNode(identifier: "unknown-node") { identifier }
          work: semanticNode(identifier: "northanger-abbey") { outgoing { predicate object } }
        }
        GRAPHQL;
    $browser = new KernelBrowser($kernel);
    $browser->jsonRequest('POST', '/api/graphql', [
        'query' => $query,
        'variables' => ['edition' => 'murray-first-edition', 'year' => 'year-1817', 'draft' => 'private-draft'],
    ]);
    expect($browser->getResponse()->getStatusCode())->toBe(200);
    $response = json_decode($browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($response)->not->toHaveKey('errors');
    $data = $response['data'];
    expect($data['edition'])->toMatchArray([
        'identifier' => 'murray-first-edition',
        'label' => 'John Murray first edition',
        'kind' => 'edition',
        'articleUrl' => '/wiki/murray-first-edition',
    ]);
    expect(array_column($data['edition']['incoming'], 'subject'))
        ->toEqualCanonicalizing(['northanger-abbey', 'persuasion']);
    expect(array_column($data['edition']['outgoing'], 'object'))
        ->toEqualCanonicalizing(['year-1817', 'year-1818']);
    $edge = $data['edition']['incoming'][0];
    expect($edge)->toMatchArray(['predicate' => 'published_in', 'object' => 'murray-first-edition']);
    $evidence = $edge['evidence'][0];
    expect($evidence['article'])->toBe($edge['subject']);
    expect($evidence['end'])->toBeGreaterThan($evidence['start']);
    $page = $browser->request('GET', $evidence['url']);
    expect($page->filter('mark')->text())->toContain('type: published_in', 'object: murray-first-edition');

    expect($data['year'])->toMatchArray([
        'identifier' => 'year-1817',
        'label' => '1817',
        'kind' => 'year',
        'articleUrl' => null,
        'incoming' => [['subject' => 'murray-first-edition', 'predicate' => 'issued_year', 'object' => 'year-1817']],
        'outgoing' => [],
    ]);
    expect($data['draft'])->toBeNull();
    expect($data['missing'])->toBeNull();
    expect(array_column($data['work']['outgoing'], 'object'))
        ->toEqualCanonicalizing(['jane-austen', 'murray-first-edition']);

    $browser->jsonRequest('POST', '/api/graphql', ['query' => '{ __schema { mutationType { name } } }']);
    $schema = json_decode($browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($schema['data']['__schema']['mutationType'])->toBeNull();
});
