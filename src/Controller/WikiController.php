<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\WikiVoter;
use App\Wiki\Application\CreateNodeInput;
use App\Wiki\Application\EditInput;
use App\Wiki\Application\ReviewInput;
use App\Wiki\Application\StaleWikiState;
use App\Wiki\Application\WikiService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class WikiController extends AbstractController
{
    public function __construct(private readonly WikiService $wiki)
    {
    }

    #[Route('/', name: 'wiki_home', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('index.html.twig', ['articles' => $this->wiki->index()]);
    }

    #[Route('/conflicts', name: 'wiki_conflicts', methods: ['GET'])]
    public function conflicts(): Response
    {
        return $this->render('conflicts.html.twig', $this->wiki->conflicts());
    }

    #[Route('/wiki/{slug}', name: 'wiki_article', methods: ['GET'])]
    public function article(string $slug): Response
    {
        $page = $this->wiki->page($slug) ?? throw $this->createNotFoundException();

        return $this->render('article.html.twig', $page);
    }

    #[Route('/wiki/{slug}/graph', name: 'wiki_graph', methods: ['GET'])]
    public function graph(string $slug): Response
    {
        return $this->render('graph.html.twig', $this->wiki->graph($slug) ?? throw $this->createNotFoundException());
    }

    #[Route('/wiki/{slug}/history', name: 'wiki_history', methods: ['GET'])]
    public function history(string $slug): Response
    {
        $page = $this->wiki->page($slug) ?? throw $this->createNotFoundException();

        return $this->render('history.html.twig', [
            'title' => $page['title'], 'slug' => $slug,
            'revisions' => $this->wiki->history($slug, $this->isGranted(WikiVoter::EDIT)),
            'reviews' => $slug === WikiService::EDITION ? $this->wiki->reviewHistory() : [],
        ]);
    }

    #[Route('/wiki/{slug}/revision/{id}', name: 'wiki_source', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function source(string $slug, int $id, Request $request): Response
    {
        $source = $this->wiki->source(
            $slug, $id, $request->query->getInt('start'), $request->query->getInt('end'), $this->isGranted(WikiVoter::EDIT),
        ) ?? throw $this->createNotFoundException();

        return $this->render('source.html.twig', ['slug' => $slug, ...$source]);
    }

    #[Route('/wiki/{slug}/edit', name: 'wiki_edit', methods: ['GET', 'POST'])]
    public function edit(string $slug, Request $request, ValidatorInterface $validator): Response
    {
        $this->denyAccessUnlessGranted(WikiVoter::EDIT);
        $page = $this->wiki->edit($slug) ?? throw $this->createNotFoundException();
        $markdown = $page['revision']->markdown;
        $expected = $page['revision']->id();
        $errors = [];
        $status = Response::HTTP_OK;

        if ($request->isMethod('POST')) {
            $this->requireToken($request, 'edit-' . $slug);
            $input = new EditInput(
                $request->request->getString('markdown'), $request->request->getInt('revision'),
                $request->request->getString('action'),
            );
            if ($input->action === 'publish') {
                $this->denyAccessUnlessGranted(WikiVoter::PUBLISH);
            }
            $markdown = $input->markdown;
            $expected = $input->expectedRevision;
            foreach ($validator->validate($input) as $violation) {
                $errors[] = (string) $violation->getMessage();
            }
            if ($errors !== []) {
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
            } elseif ($input->action !== 'preview') {
                try {
                    $this->wiki->save($slug, $input, $this->actor());

                    return $this->redirectToRoute($input->action === 'draft' ? 'wiki_edit' : 'wiki_article', [
                        'slug' => $slug,
                    ], Response::HTTP_SEE_OTHER);
                } catch (StaleWikiState $exception) {
                    $errors[] = $exception->getMessage();
                    $status = Response::HTTP_CONFLICT;
                } catch (\InvalidArgumentException $exception) {
                    $errors[] = $exception->getMessage();
                    $status = Response::HTTP_UNPROCESSABLE_ENTITY;
                }
            }
        }

        $preview = strlen($markdown) <= 200000 ? $this->wiki->preview($markdown, $slug) : ['html' => '', 'errors' => []];

        return $this->render('edit.html.twig', [
            ...$page, 'markdown' => $markdown, 'expected' => $expected, 'nodes' => $this->wiki->editorNodes(),
            'errors' => array_values(array_unique([...$errors, ...$preview['errors']])), 'preview' => $preview['html'],
            'vocabulary' => $this->wiki->editorVocabulary(),
        ], new Response(status: $status));
    }

    #[Route('/editor/nodes', name: 'wiki_create_node', methods: ['POST'])]
    public function createNode(Request $request, ValidatorInterface $validator): Response
    {
        $this->denyAccessUnlessGranted(WikiVoter::EDIT);
        $this->requireToken($request, 'wiki-create-node');
        $input = new CreateNodeInput(
            title: trim($request->request->getString('title')),
            slug: trim($request->request->getString('slug')),
            type: $request->request->getString('type'),
        );

        $errors = [];
        foreach ($validator->validate($input) as $violation) {
            $errors[] = (string) $violation->getMessage();
        }
        if (!array_key_exists($input->type, $this->wiki->editorVocabulary()['nodeTypes'])) {
            $errors[] = 'Choose a node type from the current vocabulary.';
        }
        if ($errors !== []) {
            return $this->json(['errors' => $errors], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $node = $this->wiki->createNode($input, $this->actor());
        } catch (StaleWikiState $exception) {
            return $this->json(['errors' => [$exception->getMessage()]], Response::HTTP_CONFLICT);
        }

        return $this->json([
            ...$node, 'editUrl' => $this->generateUrl('wiki_edit', ['slug' => $node['slug']]),
        ], Response::HTTP_CREATED);
    }

    #[Route('/review/edition', name: 'wiki_review', methods: ['GET', 'POST'])]
    public function review(Request $request, ValidatorInterface $validator): Response
    {
        $this->denyAccessUnlessGranted(WikiVoter::REVIEW);
        $edition = $this->wiki->page(WikiService::EDITION) ?? throw $this->createNotFoundException();
        $errors = [];
        $status = Response::HTTP_OK;

        if ($request->isMethod('POST')) {
            $this->requireToken($request, 'review-edition');
            $input = new ReviewInput(
                $request->request->getString('field'), $request->request->getString('fingerprint'),
                $request->request->getString('decision'), $request->request->getString('selected'),
                trim($request->request->getString('note')),
            );
            foreach ($validator->validate($input) as $violation) {
                $errors[] = (string) $violation->getMessage();
            }
            if ($errors !== []) {
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
            } else {
                try {
                    $this->wiki->resolve($input, $this->actor());

                    return $this->redirectToRoute('wiki_review', status: Response::HTTP_SEE_OTHER);
                } catch (StaleWikiState $exception) {
                    $errors[] = $exception->getMessage();
                    $status = Response::HTTP_CONFLICT;
                } catch (\InvalidArgumentException $exception) {
                    $errors[] = $exception->getMessage();
                    $status = Response::HTTP_UNPROCESSABLE_ENTITY;
                }
            }
        }

        return $this->render('review.html.twig', [
            'slots' => $edition['slots'], 'slug' => WikiService::EDITION, 'errors' => $errors,
        ], new Response(status: $status));
    }

    #[Route('/login', name: 'wiki_login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $authentication): Response
    {
        return $this->render('login.html.twig', [
            'error' => $authentication->getLastAuthenticationError() !== null,
            'username' => $authentication->getLastUsername(),
        ]);
    }

    #[Route('/logout', name: 'wiki_logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('Logout is handled by the firewall.');
    }

    private function requireToken(Request $request, string $purpose): void
    {
        if (!$this->isCsrfTokenValid($purpose, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('The form expired. Reload it and try again.');
        }
    }

    private function actor(): string
    {
        return $this->getUser()?->getUserIdentifier() ?? throw $this->createAccessDeniedException();
    }
}
