<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\WikiVoter;
use App\Wiki\Application\BindingSuggestionException;
use App\Wiki\Application\BindingSuggestionService;
use App\Wiki\Application\WikiService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class BindingSuggestionsController extends AbstractController
{
    public function __construct(
        private readonly WikiService $wiki,
        private readonly BindingSuggestionService $suggestions,
    ) {
    }

    #[Route('/wiki/{slug}/binding-suggestions', name: 'wiki_binding_suggestions', methods: ['POST'])]
    public function __invoke(string $slug, Request $request): Response
    {
        $this->denyAccessUnlessGranted(WikiVoter::EDIT);
        if (!$this->isCsrfTokenValid('edit-' . $slug, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('The form expired. Reload it and try again.');
        }
        $page = $this->wiki->edit($slug) ?? throw $this->createNotFoundException();
        $markdown = str_replace(["\r\n", "\r"], "\n", $request->request->getString('markdown'));
        $expected = $request->request->getInt('revision');
        $action = $request->request->getString('action');
        $session = $request->getSession();
        $nodes = $this->wiki->editorNodes();
        $vocabulary = $this->wiki->editorVocabulary();
        $vocabularyRevision = $vocabulary['revision'];
        $suggestionRevision = null;
        $batchId = null;
        $suggestions = [];
        $impact = null;
        $notice = null;
        $errors = [];
        $status = Response::HTTP_OK;

        try {
            if ($expected !== $page['revision']->id()) {
                throw new BindingSuggestionException('This article changed. Reload the editor before generating or applying suggestions.');
            }
            if ($action === 'generate') {
                if ((int) $session->get('wiki.ai.last_request', 0) > time() - 5) {
                    throw new BindingSuggestionException('Please wait a few seconds before generating again.');
                }
                $session->remove('wiki.ai.batch');
                $session->set('wiki.ai.last_request', time());
                $suggestions = $this->suggestions->suggest($markdown, $slug, $nodes);
                if ($suggestions === []) {
                    $notice = 'No usable bindings were suggested for this text.';
                } else {
                    $impact = $this->wiki->bindingImpact($slug, $this->suggestions->apply($markdown, $suggestions));
                    $suggestionRevision = $vocabularyRevision;
                    $batchId = bin2hex(random_bytes(16));
                    $session->set('wiki.ai.batch', [
                        'id' => $batchId, 'article' => $slug, 'revision' => $expected, 'source' => hash('sha256', $markdown),
                        'vocabularyRevision' => $suggestionRevision, 'suggestions' => $suggestions,
                    ]);
                }
            } elseif ($action === 'apply-suggestions') {
                $batch = $session->get('wiki.ai.batch');
                if (!is_array($batch) || ($batch['id'] ?? null) !== $request->request->getString('suggestion_batch')
                    || $batch['article'] !== $slug || $batch['revision'] !== $expected
                    || $batch['source'] !== hash('sha256', $markdown)) {
                    throw new BindingSuggestionException('The text or suggestion batch changed. Generate a new set of suggestions.');
                }

                $suggestions = $batch['suggestions'];
                $batchId = $batch['id'];
                $suggestionRevision = $batch['vocabularyRevision'];
                $selected = array_values(array_intersect_key(
                    $suggestions,
                    array_fill_keys(array_filter($request->request->all('selected_suggestions'), 'is_string'), true),
                ));
                if ($selected === []) {
                    throw new BindingSuggestionException('Select at least one suggestion to apply.');
                }
                $revisionChanged = $suggestionRevision !== $vocabularyRevision;
                if ($revisionChanged) {
                    $this->suggestions->revalidate($slug, $selected);
                }
                $proposed = $this->suggestions->apply($markdown, $selected);
                $impact = $this->wiki->bindingImpact($slug, $proposed);
                $markdown = $proposed;
                $session->remove('wiki.ai.batch');
                $suggestions = [];
                $notice = $revisionChanged
                    ? 'Selected bindings were revalidated against the active vocabulary and are in the editor. Save a draft or publish to keep them.'
                    : 'Selected bindings are in the editor. Save a draft or publish to keep them.';
            } else {
                throw $this->createNotFoundException();
            }
        } catch (BindingSuggestionException $exception) {
            $errors[] = $exception->getMessage();
            $status = Response::HTTP_UNPROCESSABLE_ENTITY;
        }

        $preview = strlen($markdown) <= 200000 ? $this->wiki->preview($markdown, $slug) : ['html' => '', 'errors' => []];

        return $this->render('edit.html.twig', [
            ...$page,
            'markdown' => $markdown,
            'expected' => $expected,
            'nodes' => $nodes,
            'vocabulary' => $vocabulary,
            'errors' => [...$errors, ...$preview['errors']],
            'preview' => $preview['html'],
            'suggestions' => $suggestions,
            'suggestionRevision' => $suggestionRevision,
            'suggestionBatch' => $batchId,
            'suggestionImpact' => $impact,
            'suggestionNotice' => $notice,
        ], new Response(status: $status));
    }
}
