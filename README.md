# Jane Austen Wiki

A Symfony prototype for publishing Markdown, extracting source-backed claims
with BindingEngine, and reviewing competing claims. The seeded wiki uses the
shared John Murray edition of *Northanger Abbey* and *Persuasion*.

## Run locally

Use Docker Compose, or a compatible Docker context. The app binds to loopback.
Create a gitignored `.env` file with unique values for `APP_SECRET` and
`POSTGRES_PASSWORD`. Use random hexadecimal values so the database password
is safe in a connection URL. Set `WIKI_EDITOR_HASH=unconfigured` temporarily,
then build the image and generate a password hash interactively:

```sh
docker compose build app
docker compose run --rm --no-deps app composer install
docker compose run --rm --no-deps app php bin/console security:hash-password
```

Choose the Symfony in-memory user class if the command prompts for a class.
Set `WIKI_EDITOR_HASH` to the generated hash in **single quotes** in `.env`
so Compose preserves dollar signs. The editorial username is `editor`.

```sh
docker compose run --rm app php bin/console doctrine:migrations:migrate --no-interaction
docker compose run --rm app php bin/console wiki:seed
docker compose run --rm assets npm ci
docker compose run --rm assets npm run build
docker compose run --rm app sassc assets/wiki.scss public/wiki.css
docker compose up -d app
```

The `wiki:seed` command skips articles that already exist.

Open [Jane Austen Wiki](http://localhost:8080/). Set `WIKI_PORT` in `.env` to
use a different port.

## Try the review

1. Open either novel. The issue year is under review with an evidence link
   for each claimed value.
2. Sign in, open **Edition review**, and accept 1817 with a reason.
3. Open **Source note: First edition** and change the binding's
   `type: issued_year` to `type: title_page_year`. You can preview it or save a
   draft before publishing.
4. Both novels show **Year issued 1817** and **Title page year 1818**. Open the
   edition's history to inspect the earlier decision and its source revision.

The source note intentionally starts with the printed year classified as an
issue year so the demo exercises a real editorial correction. The source
pages link to the underlying object record and the Cambridge introduction.

## Use the visual editor

Open **Edit article**. The visual editor supports paragraphs, headings, bold,
italic, and editable binding chips. Use **Markdown** for syntax outside that
subset. Pasting into the visual editor inserts plain text.

Select a phrase and choose **Bind text**. Pick an existing wiki node for a
mention, or choose a subject, relationship, and target to author a graph edge.
The picker and inline binding recognition use the vocabulary loaded for the
article. **Create a node** saves a separate draft article and selects it in the
picker. Insert the binding and save or publish the article you were editing.
Open the draft link to edit or publish the new node separately.

## Generate bindings with OpenAI

Set `OPENAI_API_KEY` in the gitignored `.env` and recreate the app container.
`OPENAI_MODEL` is optional and defaults to `gpt-5.4-mini`.

Open **Edit article** and click **Generate bindings**. The server sends eligible
plain-text excerpts, an excerpt-relevant slice of the active vocabulary,
and matching published nodes to the OpenAI Responses API. The prototype makes one request per
click, considers up to 12,000 bytes of Markdown and caps the response at 1,200
output tokens. The picker sees the full vocabulary, and BindingEngine validates proposals
against it. Existing bindings, links, and code remain intact.

Review the proposed bindings and the projected effect on conflicts. Each batch
records its vocabulary revision. If the active revision changes before you
apply a batch, the selected suggestions are revalidated. Choose
**Apply selected to editor** to insert them without changing the saved article.
Review the result, then use **Save draft** or **Publish** to keep it. The
published Conflicts page updates after publication.

## Activate a vocabulary revision

`config/vocabulary.active.json` holds the active SHA-256 revision.
`config/vocabularies/` stores its immutable JSON snapshots. Copy a snapshot to a
working file to make changes, then activate that file from the app container:

```sh
docker compose run --rm app php bin/console wiki:vocabulary:activate /app/vocabulary-draft.json
```

Activation validates the JSON, writes the immutable snapshot, warms the
Symfony filesystem cache, and replaces the manifest. Keep the manifest and
the referenced snapshot together when deploying. Activate a previous
snapshot to roll back. If the cache is cleared, the provider rebuilds the
active entry from the immutable snapshot. A request reads the manifest once
and uses the same parsed vocabulary for its entire operation.

## Query the semantic graph

The read-only API Platform endpoint is `POST /api/graphql` with
`Content-Type: application/json`. It exposes the same published evidence as
the wiki and accepts anonymous queries. Draft articles and draft-only claims
are outside its scope.

```graphql
query EditionGraph($identifier: String!) {
  semanticNode(identifier: $identifier) {
    identifier
    label
    kind
    articleUrl
    incoming { subject predicate object }
    outgoing {
      subject
      predicate
      object
      evidence { article revision start end url }
    }
  }
}
```

Pass `{"identifier":"murray-first-edition"}` as the GraphQL variables.
The result contains a node's direct edges. Query another `subject` or `object`
identifier to follow the graph. Identifiers such as `year-1817` can have edges
without having an article. Unknown identifiers return `null`. Each evidence
URL opens the recorded revision and highlights the half-open byte span
given by `start` and `end`.

## Test in isolation

```sh
docker compose run --rm -e APP_ENV=test app php bin/console doctrine:database:create --if-not-exists
docker compose run --rm -e APP_ENV=test app php bin/console doctrine:migrations:migrate --no-interaction
docker compose run --rm app composer test
```

The application test resets tables in `wiki_test` only. The editor account
is configured for local demonstration. This prototype recomputes claims from
the published corpus on demand, and uses an edition-level write lock to
serialize publication and review. It has no background indexing or account
administration UI.
