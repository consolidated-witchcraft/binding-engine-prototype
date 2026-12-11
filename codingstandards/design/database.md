# Database Standards

- Use Doctrine ORM and Doctrine Migrations with PostgreSQL in development,
  tests, and deployments. Keep connection configuration in the environment.
- Store drafts and published revisions as immutable snapshots. Keep the
  current published revision in a separate reference. Review history MUST
  retain the revision and evidence that informed each decision.
- Enforce integrity with appropriate unique keys and foreign keys. Use
  transactions for publishing and resolution transitions. Apply an expected
  revision or equivalent concurrency check when saving from an editor.
- Generate schema changes with Symfony's `doctrine:migrations:diff` command
  in the application container. Review the generated migration and verify it
  against PostgreSQL before committing it. If generation cannot express the
  required change, describe the reason and proposed adjustment before editing
  the migration by hand.
- Commit migrations with the code that requires them. Tests MUST use an
  isolated PostgreSQL test database and apply the same migrations.
