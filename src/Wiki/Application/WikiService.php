<?php

declare(strict_types=1);

namespace App\Wiki\Application;

use App\Wiki\Domain\Article;
use App\Wiki\Domain\Review;
use App\Wiki\Domain\ReviewPolicy;
use App\Wiki\Domain\Revision;
use ConsolidatedWitchcraft\BindingEngine\Projection\EntityProjection;
use League\CommonMark\CommonMarkConverter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class WikiService
{
    public const string EDITION = 'murray-first-edition';
    private const array FIELDS = ['issued_year' => 'Year issued', 'title_page_year' => 'Title page year'];

    public function __construct(
        private WikiStoreInterface $store,
        private BindingPipeline $pipeline,
        #[Autowire('%kernel.project_dir%')] private string $root,
    ) {
    }

    /** @return list<array{slug: string, title: string}> */
    public function index(): array
    {
        $articles = [];
        foreach ($this->store->articles() as $article) {
            if ($article->publishedRevision() !== null) {
                $articles[] = ['slug' => $article->slug, 'title' => $article->title];
            }
        }

        return $articles;
    }

    /** @return array{slug:string,title:string,revision:Revision,html:string,slots:array}|null */
    public function page(string $slug): ?array
    {
        $article = $this->store->article($slug);
        $revision = $this->published($article);
        if ($article === null || $revision === null) {
            return null;
        }

        $dataset = $this->dataset();
        $edition = $slug === self::EDITION;
        foreach ($dataset['claims'] as $claim) {
            $projection = $claim['projection'];
            $edition = $edition || (($projection['relationshipType'] ?? null) === 'published_in'
                && $projection['subject'] === $slug && $projection['object'] === self::EDITION);
        }

        return [
            'slug' => $article->slug,
            'title' => $article->title,
            'revision' => $revision,
            'html' => $this->preview($revision->markdown, $slug)['html'],
            'slots' => $edition ? $this->slots($dataset) : [],
        ];
    }

    public function graph(string $slug): ?array
    {
        $article = $this->store->article($slug);
        if ($article === null || $article->publishedRevision() === null) {
            return null;
        }

        $titles = [];
        foreach ($this->store->articles() as $publishedArticle) {
            if ($publishedArticle->publishedRevision() !== null) {
                $titles[$publishedArticle->slug] = $publishedArticle->title;
            }
        }

        $dataset = $this->dataset();
        $groups = $this->groupRelationships($dataset['claims'], $titles);
        $hasEdition = isset($groups[$slug]['published_in'][self::EDITION]);

        $slots = $this->slots($dataset);
        $connections = ['incoming' => [], 'outgoing' => [], 'edition' => [], 'authored' => []];
        foreach ($groups as $subject => $types) {
            foreach ($types as $type => $objects) {
                foreach ($objects as $object => $evidence) {
                    $field = $subject === self::EDITION ? ($slots[$type] ?? null) : null;
                    $edge = [
                        'subject' => $this->graphNode($subject, $titles),
                        'object' => $this->graphNode((string) $object, $titles),
                        'type' => str_replace('_', ' ', $type),
                        'evidence' => $evidence,
                        'status' => $field !== null && $field['conflict']
                            ? ($field['selected'] === $object ? 'Accepted' : 'Competing claim')
                            : null,
                    ];
                    if ($subject === $slug) {
                        $connections['outgoing'][] = $edge;
                    } elseif ($object === $slug) {
                        $connections['incoming'][] = $edge;
                    } elseif ($hasEdition && $subject === self::EDITION && $field !== null) {
                        $connections['edition'][] = $edge;
                    } elseif (in_array($slug, array_column($evidence, 'article'), true)) {
                        $connections['authored'][] = $edge;
                    }
                }
            }
        }

        return ['focus' => $this->graphNode($slug, $titles), ...$connections];
    }

    /** @return array{identifier:string,label:string,kind:string,articleSlug:?string,incoming:array,outgoing:array}|null */
    public function semanticNode(string $identifier): ?array
    {
        $dataset = $this->dataset();
        $titles = array_column($this->index(), 'title', 'slug');
        $entities = [];
        foreach ($dataset['claims'] as $claim) {
            $projection = $claim['projection'];
            if ($projection['projectionType'] === 'entity') {
                $entities[$projection['identifier']] ??= $projection;
            }
        }
        $incoming = [];
        $outgoing = [];
        foreach ($this->groupRelationships($dataset['claims'], $titles) as $subject => $types) {
            foreach ($types as $predicate => $objects) {
                foreach ($objects as $object => $evidence) {
                    $subject = (string) $subject;
                    $object = (string) $object;
                    if ($subject !== $identifier && $object !== $identifier) {
                        continue;
                    }
                    $edge = [
                        'key' => hash('sha256', json_encode([$subject, $predicate, $object], JSON_THROW_ON_ERROR)),
                        'subject' => $subject,
                        'predicate' => $predicate,
                        'object' => $object,
                        'evidence' => $evidence,
                    ];
                    if ($subject === $identifier) {
                        $outgoing[] = $edge;
                    }
                    if ($object === $identifier) {
                        $incoming[] = $edge;
                    }
                }
            }
        }

        $entity = $entities[$identifier] ?? null;
        if ($entity === null && $incoming === [] && $outgoing === []) {
            return null;
        }

        $node = $this->graphNode($identifier, $titles);
        $year = preg_match('/^year-[0-9]{4}$/D', $identifier) === 1;

        return [
            'identifier' => $identifier,
            'label' => $titles[$identifier] ?? $entity['label'] ?? $node['title'],
            'kind' => $entity['entityType'] ?? ($year ? 'year' : 'reference'),
            'articleSlug' => $node['slug'],
            'incoming' => $incoming,
            'outgoing' => $outgoing,
        ];
    }

    /** @param array<string, string> $titles */
    private function groupRelationships(array $claims, array $titles): array
    {
        $groups = [];
        foreach ($claims as $claim) {
            $projection = $claim['projection'];
            if ($projection['projectionType'] !== 'relationship') {
                continue;
            }

            $assertion = $projection['originatingAssertion'];
            $context = $assertion['sourceContext'];
            $groups[$projection['subject']][$projection['relationshipType']][$projection['object']][] = [
                'key' => $claim['id'],
                'article' => $context['documentId'],
                'title' => $titles[$context['documentId']] ?? $context['documentId'],
                'revision' => (int) $context['revisionId'],
                'start' => $assertion['sourceSpan']['start'],
                'end' => $assertion['sourceSpan']['end'],
            ];
        }

        return $groups;
    }

    public function conflicts(): array
    {
        $dataset = $this->dataset();
        $titles = array_column($this->index(), 'title', 'slug');
        if ($dataset['conflicts'] === []) {
            return ['items' => [], 'hasEdition' => isset($titles[self::EDITION])];
        }

        $claims = array_column($dataset['claims'], 'projection', 'id');
        $slots = $this->slots($dataset);
        $items = [];
        foreach ($dataset['conflicts'] as $conflict) {
            $firstClaim = $claims[$conflict['candidates'][0]['claimId']];
            $type = $firstClaim['relationshipType'];
            $inverse = $conflict['field'] === 'subject';
            $anchor = $firstClaim[$inverse ? 'object' : 'subject'];
            $edition = !$inverse && $anchor === self::EDITION && isset($slots[$type]);
            $slot = $edition ? $slots[$type] : null;
            $status = match (true) {
                $slot !== null && $slot['selected'] !== null => 'Accepted',
                $slot !== null && $slot['review']?->decision === 'defer' => 'Deferred',
                default => 'Needs review',
            };

            $candidates = [];
            foreach ($conflict['candidates'] as $candidate) {
                $value = $candidate['value'];
                $assertion = $claims[$candidate['claimId']]['originatingAssertion'];
                $context = $assertion['sourceContext'];
                $candidates[$value] ??= [
                    'node' => $this->graphNode($value, $titles),
                    'selected' => $slot !== null && $slot['selected'] === $value,
                    'evidence' => [],
                ];
                $candidates[$value]['evidence'][] = [
                    'article' => $context['documentId'],
                    'title' => $titles[$context['documentId']] ?? $context['documentId'],
                    'revision' => (int) $context['revisionId'],
                    'start' => $assertion['sourceSpan']['start'],
                    'end' => $assertion['sourceSpan']['end'],
                ];
            }
            ksort($candidates, SORT_STRING);

            $label = $slot['label'] ?? ucfirst(str_replace('_', ' ', $type));
            $items[] = [
                'id' => $conflict['id'],
                'node' => $this->graphNode($anchor, $titles),
                'label' => $inverse ? $label . ' (incoming)' : $label,
                'status' => $status,
                'editable' => $edition,
                'candidates' => array_values($candidates),
            ];
        }

        return ['items' => $items, 'hasEdition' => isset($titles[self::EDITION])];
    }

    /** @param array<string, string> $titles */
    private function graphNode(string $identifier, array $titles): array
    {
        return [
            'title' => $titles[$identifier] ?? (str_starts_with($identifier, 'year-') ? substr($identifier, 5) : $identifier),
            'slug' => isset($titles[$identifier]) ? $identifier : null,
        ];
    }

    /** @return array{title:string,slug:string,revision:Revision,isPublished:bool}|null */
    public function edit(string $slug): ?array
    {
        $article = $this->store->article($slug);
        $id = $article?->latestRevision();
        if ($article === null || $id === null || ($revision = $this->store->revision($id)) === null) {
            return null;
        }

        return [
            'title' => $article->title,
            'slug' => $slug,
            'revision' => $revision,
            'isPublished' => $article->publishedRevision() !== null,
        ];
    }

    public function editorVocabulary(): array
    {
        $vocabulary = $this->pipeline->editorVocabulary();
        $nodeTypes = [];
        foreach ($vocabulary['types'] as $key => $definition) {
            if (in_array('shorthand', $definition['shapes'], true)) {
                $nodeTypes[$key] = $definition['label'];
            }
        }

        return [
            ...$vocabulary,
            'nodeTypes' => $nodeTypes,
            'relationshipTypes' => $vocabulary['types']['relationship']['attributes']['type']['values'] ?? [],
        ];
    }

    /** @return list<array{slug:string,title:string,type:string,draft:bool}> */
    public function editorNodes(): array
    {
        $nodes = [];
        foreach ($this->store->articles() as $article) {
            $revision = $article->publishedRevision() ?? $article->latestRevision();
            $source = $revision !== null ? $this->store->revision($revision) : null;
            if ($source === null) {
                continue;
            }

            $analysis = $this->pipeline->analyse($source->markdown, $article->slug, (string) $revision);
            foreach ($analysis->projections as $projection) {
                if ($projection instanceof EntityProjection && $projection->getIdentifier() === $article->slug) {
                    $nodes[] = [
                        'slug' => $article->slug,
                        'title' => $article->title,
                        'type' => $projection->getEntityType(),
                        'draft' => $article->publishedRevision() === null,
                    ];
                    break;
                }
            }
        }

        return $nodes;
    }

    /** @return array{slug:string,title:string,type:string,draft:bool} */
    public function createNode(CreateNodeInput $input, string $actor): array
    {
        return $this->store->write(function () use ($input, $actor): array {
            if ($this->store->article($input->slug) !== null) {
                throw new StaleWikiState('That identifier is already in use. Choose the existing node or use another identifier.');
            }

            $markdown = sprintf('@%s[%s](%s)', $input->type, $input->slug, $input->title) . "\n";
            $article = new Article($input->slug, $input->title);
            $revision = new Revision($input->slug, $markdown, $actor, new \DateTimeImmutable(), false);
            $this->store->persist($article);
            $this->store->persist($revision);
            $this->store->flush();
            $article->save($revision->id(), false);

            return ['slug' => $input->slug, 'title' => $input->title, 'type' => $input->type, 'draft' => true];
        });
    }

    /** @return array{html:string,errors:list<string>} */
    public function preview(string $markdown, string $slug): array
    {
        $analysis = $this->pipeline->analyse($markdown, $slug, 'preview');
        foreach (array_reverse($analysis->bindings) as $binding) {
            $label = preg_replace('/([[:punct:]])/u', '\\\\$1', $binding['label']) ?? $binding['label'];
            $markdown = substr_replace($markdown, $label, $binding['start'], $binding['end'] - $binding['start']);
        }
        $converter = new CommonMarkConverter(['html_input' => 'escape', 'allow_unsafe_links' => false]);

        return ['html' => (string) $converter->convert($markdown), 'errors' => $analysis->errors];
    }

    /** @return array{changed:array,cleared:array} */
    public function bindingImpact(string $slug, string $markdown): array
    {
        $analysis = $this->pipeline->analyse($markdown, $slug, 'ai-preview');
        if ($analysis->errors !== []) {
            throw new BindingSuggestionException('The proposed bindings do not pass current vocabulary validation.');
        }

        $revisions = [];
        foreach ($this->store->articles() as $article) {
            $revision = $this->published($article);
            if ($revision !== null && $article->slug !== $slug) {
                $revisions[] = $revision;
            }
        }
        $before = $this->conflictValues($this->dataset());
        $after = $this->conflictValues($this->pipeline->dataset($revisions, $analysis));

        return [
            'changed' => array_values(array_filter(
                $after,
                static fn (array $conflict, string $key): bool => ($before[$key]['values'] ?? null) !== $conflict['values'],
                ARRAY_FILTER_USE_BOTH,
            )),
            'cleared' => array_values(array_diff_key($before, $after)),
        ];
    }

    private function conflictValues(array $dataset): array
    {
        $bySlot = [];
        foreach ($dataset['conflicts'] as $conflict) {
            $key = $conflict['subjectKey'] . '|' . $conflict['field'];
            $values = array_values(array_unique(array_column($conflict['candidates'], 'value')));
            sort($values, SORT_STRING);
            $bySlot[$key] = ['slot' => $conflict['subjectKey'], 'values' => $values];
        }

        return $bySlot;
    }

    public function save(string $slug, EditInput $input, string $actor): int
    {
        $analysis = $this->pipeline->analyse($input->markdown, $slug, 'preview');
        $publish = $input->action === 'publish';
        if ($publish && $analysis->errors !== []) {
            throw new \InvalidArgumentException('Resolve the markup diagnostics before publishing.');
        }

        return $this->store->write(function () use ($slug, $input, $actor, $publish): int {
            $article = $this->store->article($slug);
            if ($article === null || $article->latestRevision() !== $input->expectedRevision) {
                throw new StaleWikiState('This article changed. Reload the editor before saving.');
            }
            $revision = new Revision($slug, $input->markdown, $actor, new \DateTimeImmutable(), $publish);
            $this->store->persist($revision);
            $this->store->flush();
            $article->save($revision->id(), $publish);

            if ($publish) {
                foreach ($this->slots($this->dataset()) as $field => $slot) {
                    if ($slot['review'] !== null && ReviewPolicy::requiresReview($slot['review'], $slot['values'])) {
                        $this->record($field, 'reopened', null, $slot, 'Candidate values changed after publication.', $actor);
                    }
                }
            }

            return $revision->id();
        });
    }

    public function resolve(ReviewInput $input, string $actor): void
    {
        $this->store->write(function () use ($input, $actor): void {
            $slot = $this->slots($this->dataset())[$input->field] ?? null;
            if ($slot === null || !$slot['conflict'] || $slot['fingerprint'] !== $input->fingerprint) {
                throw new StaleWikiState('These candidates changed. Reload the review before recording a decision.');
            }
            $selected = $input->decision === 'accept' ? $input->selected : null;
            if ($selected !== null && !in_array($selected, $slot['values'], true)) {
                throw new \InvalidArgumentException('Select a current candidate.');
            }
            $this->record($input->field, $input->decision, $selected, $slot, trim($input->note), $actor);
        });
    }

    /** @return list<Review> */
    public function reviewHistory(): array
    {
        return $this->store->reviews();
    }

    /** @return list<Revision> */
    public function history(string $slug, bool $includeDrafts): array
    {
        return array_values(array_filter(
            $this->store->history($slug),
            static fn (Revision $revision): bool => $includeDrafts || $revision->published,
        ));
    }

    /** @return array{revision:Revision,before:string,marked:string,after:string}|null */
    public function source(string $slug, int $id, int $start, int $end, bool $includeDrafts): ?array
    {
        $revision = $this->store->revision($id);
        if ($revision === null || $revision->article !== $slug || (!$includeDrafts && !$revision->published)) {
            return null;
        }
        $text = $revision->markdown;
        if ($start < 0 || $end < $start || $end > strlen($text)) {
            return null;
        }
        $before = substr($text, 0, $start);
        $marked = substr($text, $start, $end - $start);
        $after = substr($text, $end);
        if (!mb_check_encoding([$before, $marked, $after], 'UTF-8')) {
            return null;
        }

        return ['revision' => $revision, 'before' => $before, 'marked' => $marked, 'after' => $after];
    }

    public function seed(): void
    {
        $fixtures = [
            'jane-austen' => 'Jane Austen',
            'steventon' => 'Steventon',
            'northanger-abbey' => 'Northanger Abbey',
            'persuasion' => 'Persuasion',
            self::EDITION => 'John Murray first edition',
            'source-first-edition' => 'Source note: First edition',
            'source-cambridge' => 'Source note: Cambridge edition',
        ];
        $this->store->write(function () use ($fixtures): void {
            foreach ($fixtures as $slug => $title) {
                if ($this->store->article($slug) !== null) {
                    continue;
                }
                $markdown = file_get_contents($this->root . '/fixtures/' . $slug . '.md');
                if ($markdown === false || $this->pipeline->analyse($markdown, $slug, 'seed')->errors !== []) {
                    throw new \LogicException('Could not validate fixture ' . $slug);
                }

                $article = new Article($slug, $title);
                $revision = new Revision($slug, $markdown, 'fixture', new \DateTimeImmutable(), true);
                $this->store->persist($article);
                $this->store->persist($revision);
                $this->store->flush();
                $article->save($revision->id(), true);
            }
        });
    }

    private function published(?Article $article): ?Revision
    {
        $id = $article?->publishedRevision();

        return $id !== null ? $this->store->revision($id) : null;
    }

    private function dataset(): array
    {
        $revisions = [];
        foreach ($this->store->articles() as $article) {
            $revision = $this->published($article);
            if ($revision !== null) {
                $revisions[] = $revision;
            }
        }

        return $this->pipeline->dataset($revisions);
    }

    private function slots(array $dataset): array
    {
        $reviews = [];
        foreach ($this->store->reviews() as $review) {
            if ($review->subject === self::EDITION) {
                $reviews[$review->field] ??= $review;
            }
        }
        $slots = [];
        foreach (self::FIELDS as $field => $label) {
            $evidence = [];
            foreach ($dataset['claims'] as $claim) {
                $projection = $claim['projection'];
                if (($projection['relationshipType'] ?? null) === $field && $projection['subject'] === self::EDITION) {
                    $assertion = $projection['originatingAssertion'];
                    $evidence[] = [
                        'value' => $projection['object'],
                        'article' => $assertion['sourceContext']['documentId'],
                        'revision' => (int) $assertion['sourceContext']['revisionId'],
                        'start' => $assertion['sourceSpan']['start'],
                        'end' => $assertion['sourceSpan']['end'],
                        'raw' => $assertion['raw'],
                    ];
                }
            }
            $values = array_values(array_unique(array_column($evidence, 'value')));
            sort($values, SORT_STRING);
            $review = $reviews[$field] ?? null;
            $conflict = false;
            foreach ($dataset['conflicts'] as $record) {
                $conflict = $conflict || $record['subjectKey'] === 'relationship:' . $field . ':subject:' . self::EDITION;
            }
            $selected = count($values) === 1 ? $values[0] : null;
            if ($conflict && $review?->decision === 'accept' && !ReviewPolicy::requiresReview($review, $values)) {
                $selected = $review->selected;
            }
            $slots[$field] = [
                'label' => $label, 'evidence' => $evidence, 'values' => $values, 'selected' => $selected,
                'conflict' => $conflict, 'review' => $review,
                'fingerprint' => hash('sha256', json_encode([$values, $evidence, $review?->id()], JSON_THROW_ON_ERROR)),
            ];
        }

        return $slots;
    }

    private function record(string $field, string $decision, ?string $selected, array $slot, string $note, string $actor): void
    {
        $this->store->persist(new Review(
            self::EDITION, $field, $decision, $selected, $slot['values'], $slot['evidence'], $note, $actor,
            new \DateTimeImmutable(),
        ));
    }
}
