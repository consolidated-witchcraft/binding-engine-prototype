<?php

declare(strict_types=1);

use App\Wiki\Infrastructure\VocabularyProvider;
use ConsolidatedWitchcraft\BindingEngine\VocabularyLoader\Exceptions\MissingRequiredKeyException;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Filesystem\Filesystem;

it('loads a cached immutable revision across providers and picks up a newly activated manifest on reset', function (): void {
    $root = dirname(__DIR__, 2);
    $files = new Filesystem();
    $directory = sys_get_temp_dir() . '/wiki-vocabulary-test-' . bin2hex(random_bytes(10));
    $manifest = $directory . '/vocabulary.active.json';
    $cache = $directory . '/cache';
    $source = $directory . '/vocabulary.json';
    $seedManifest = json_decode($files->readFile($root . '/config/vocabulary.active.json'), true, flags: JSON_THROW_ON_ERROR);
    $seed = $root . '/config/vocabularies/' . $seedManifest['revision'] . '.json';

    try {
        $writer = new VocabularyProvider(new FilesystemAdapter(directory: $cache), $manifest);
        $initial = $writer->activate($seed);
        expect($initial->revision)->toBe(hash('sha256', $files->readFile($seed)));

        // A second provider can use the persistent entry without reopening the source snapshot.
        $snapshotPath = $directory . '/vocabularies/' . $initial->revision . '.json';
        $files->rename($snapshotPath, $snapshotPath . '.temporarily-unavailable');
        $reader = new VocabularyProvider(new FilesystemAdapter(directory: $cache), $manifest);
        $first = $reader->snapshot();
        expect($first->vocabulary->getIdentifier())->toBe('austen-wiki');

        $definition = json_decode($files->readFile($seed), true, flags: JSON_THROW_ON_ERROR);
        $definition['version'] = '0.1.1';
        $files->dumpFile($source, json_encode($definition, JSON_THROW_ON_ERROR));
        $next = $writer->activate($source);
        expect($next->revision)->not->toBe($initial->revision);
        expect($reader->snapshot())->toBe($first);

        $reader->reset();
        expect($reader->snapshot()->revision)->toBe($next->revision);
        expect($reader->snapshot()->vocabulary->getVersion())->toBe('0.1.1');

        $files->dumpFile($source, '{"identifier":"incomplete"}');
        expect(fn () => $writer->activate($source))->toThrow(MissingRequiredKeyException::class, 'Missing required key "label".');
        $reader->reset();
        expect($reader->snapshot()->revision)->toBe($next->revision);
    } finally {
        $files->remove($directory);
    }
});
