<?php

declare(strict_types=1);

namespace App\Wiki\Application;

use App\Wiki\Domain\Revision;
use ConsolidatedWitchcraft\BindingEngine\Assertions\AstAssertionExtractor;
use ConsolidatedWitchcraft\BindingEngine\Assertions\SourceContext;
use ConsolidatedWitchcraft\BindingEngine\Conflicts\ConflictDetector;
use ConsolidatedWitchcraft\BindingEngine\Conflicts\RuleLoading\JsonConflictRuleLoader;
use ConsolidatedWitchcraft\BindingEngine\Conflicts\Rules\RelationshipCardinalityConflictRuleDefinition;
use ConsolidatedWitchcraft\BindingEngine\Dataset\DatasetArraySerializer;
use ConsolidatedWitchcraft\BindingEngine\Dataset\DatasetBuilder;
use ConsolidatedWitchcraft\BindingEngine\Parser\Parser;
use ConsolidatedWitchcraft\BindingEngine\Projection\Extraction\CompositeProjectionExtractor;
use ConsolidatedWitchcraft\BindingEngine\Projection\Extraction\EntityProjectionExtractor;
use ConsolidatedWitchcraft\BindingEngine\Projection\Extraction\RelationshipProjectionExtractor;
use ConsolidatedWitchcraft\BindingEngine\Projection\ProjectionSet;
use ConsolidatedWitchcraft\BindingEngine\Vocabulary\Validator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class BindingPipeline
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')] private string $root,
        private VocabularyProviderInterface $vocabularies,
    ) {
    }

    public function analyse(string $markdown, string $article, string $revision): RevisionAnalysis
    {
        $parsed = (new Parser())->parse($markdown);
        if ($parsed->hasErrors()) {
            return new RevisionAnalysis(array_map(
                static fn ($diagnostic): string => $diagnostic->getMessage(),
                $parsed->getDiagnostics(),
            ));
        }

        $vocabulary = $this->vocabularies->snapshot()->vocabulary;
        $validated = (new Validator($vocabulary))->validate($parsed->getDocument());
        if ($validated->hasErrors()) {
            return new RevisionAnalysis(array_map(
                static fn ($diagnostic): string => $diagnostic->getMessage(),
                $validated->getDiagnostics(),
            ));
        }

        $assertions = (new AstAssertionExtractor())->extract($parsed->getDocument(), new SourceContext(
            sourceId: 'austen-wiki',
            documentId: $article,
            revisionId: $revision,
            vocabularyIdentifier: $vocabulary->getIdentifier(),
            vocabularyVersion: $vocabulary->getVersion(),
        ));
        $extractor = new CompositeProjectionExtractor([new EntityProjectionExtractor(), new RelationshipProjectionExtractor()]);
        $projections = $extractor->extract($assertions)->getProjections();
        $bindings = [];
        foreach ($assertions->getAssertions() as $assertion) {
            $span = $assertion->getSourceSpan();
            $bindings[] = [
                'start' => $span->getStart(),
                'end' => $span->getEnd(),
                'label' => $assertion->getLabel() ?? $assertion->getShorthandValue() ?? $assertion->getRaw(),
            ];
        }

        return new RevisionAnalysis([], $projections, $bindings);
    }

    /** @param iterable<Revision> $revisions */
    public function dataset(iterable $revisions, ?RevisionAnalysis $preview = null): array
    {
        $projections = [];
        foreach ($revisions as $revision) {
            $analysis = $this->analyse($revision->markdown, $revision->article, (string) $revision->id());
            array_push($projections, ...$analysis->projections);
        }
        if ($preview !== null) {
            array_push($projections, ...$preview->projections);
        }
        $projectionSet = new ProjectionSet($projections);
        $rules = (new JsonConflictRuleLoader([new RelationshipCardinalityConflictRuleDefinition()]))
            ->load($this->configuration('conflict-rules'));
        $conflicts = (new ConflictDetector($rules))->detect($projectionSet);

        return (new DatasetArraySerializer())->serialize((new DatasetBuilder())->build($projectionSet, $conflicts));
    }

    public function editorVocabulary(): array
    {
        return $this->vocabularies->snapshot()->editorMetadata;
    }

    private function configuration(string $name): string
    {
        $configuration = file_get_contents($this->root . '/config/' . $name . '.json');

        return $configuration === false ? throw new \LogicException('Missing wiki configuration.') : $configuration;
    }
}
