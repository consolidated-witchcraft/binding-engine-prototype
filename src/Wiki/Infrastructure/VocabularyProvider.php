<?php

declare(strict_types=1);

namespace App\Wiki\Infrastructure;

use App\Wiki\Application\VocabularyProviderInterface;
use App\Wiki\Application\VocabularySnapshot;
use Composer\InstalledVersions;
use ConsolidatedWitchcraft\BindingEngine\VocabularyLoader\JsonVocabularyLoader;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Service\ResetInterface;

final class VocabularyProvider implements VocabularyProviderInterface, ResetInterface
{
    private const string CACHE_FORMAT = 'wiki-vocabulary-2';
    private ?VocabularySnapshot $current = null;

    public function __construct(
        #[Autowire(service: 'wiki.vocabulary.cache')] private readonly CacheInterface $cache,
        #[Autowire('%env(default:wiki.vocabulary.manifest_default:WIKI_VOCABULARY_MANIFEST)%')]
        private readonly string $manifest,
    ) {
    }

    public function snapshot(): VocabularySnapshot
    {
        if ($this->current !== null) {
            return $this->current;
        }

        $files = new Filesystem();
        $manifest = json_decode($files->readFile($this->manifest), true, flags: JSON_THROW_ON_ERROR);
        $revision = $manifest['revision'] ?? null;
        if (!is_string($revision) || preg_match('/^[a-f0-9]{64}$/D', $revision) !== 1) {
            throw new \UnexpectedValueException('The active vocabulary manifest requires a SHA-256 revision.');
        }

        return $this->current = $this->cache->get($this->key($revision), function () use ($files, $revision): VocabularySnapshot {
            $json = $files->readFile($this->revisionPath($revision));
            if (!hash_equals($revision, hash('sha256', $json))) {
                throw new \UnexpectedValueException('The vocabulary revision does not match its content hash.');
            }

            return $this->parse($revision, $json);
        });
    }

    public function activate(string $source): VocabularySnapshot
    {
        $files = new Filesystem();
        $json = $files->readFile($source);
        $revision = hash('sha256', $json);
        $snapshot = $this->parse($revision, $json);

        $files->dumpFile($this->revisionPath($revision), $json);
        $this->cache->get($this->key($revision), static fn (): VocabularySnapshot => $snapshot);
        $files->dumpFile($this->manifest, json_encode(
            ['revision' => $revision],
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT,
        ) . "\n");

        return $this->current = $snapshot;
    }

    public function reset(): void
    {
        $this->current = null;
    }

    private function revisionPath(string $revision): string
    {
        return dirname($this->manifest) . '/vocabularies/' . $revision . '.json';
    }

    private function key(string $revision): string
    {
        return hash('sha256', implode('|', [
            self::CACHE_FORMAT,
            InstalledVersions::getReference('consolidated-witchcraft/binding-engine-vocabulary'),
            InstalledVersions::getReference('consolidated-witchcraft/binding-engine-vocabulary-loader'),
            $revision,
        ]));
    }

    private function parse(string $revision, string $json): VocabularySnapshot
    {
        $vocabulary = (new JsonVocabularyLoader())->load($json);
        $types = [];
        foreach ($vocabulary->getBindingTypeDefinitions() as $definition) {
            $attributes = [];
            foreach ($definition->getAttributeDefinitions() as $attribute) {
                $attributes[$attribute->getIdentifier()] = [
                    'required' => $attribute->isRequired(),
                    'repeatable' => $attribute->isRepeatable(),
                    'values' => $attribute->getAllowedValues(),
                ];
            }
            $types[$definition->getIdentifier()] = [
                'label' => $definition->getLabel(),
                'shapes' => array_map(static fn ($shape): string => $shape->value, $definition->getAllowedPayloadShapes()),
                'attributes' => $attributes,
            ];
        }

        return new VocabularySnapshot($revision, $vocabulary, [
            'revision' => $revision,
            'identifier' => $vocabulary->getIdentifier(),
            'version' => $vocabulary->getVersion(),
            'types' => $types,
        ]);
    }
}
