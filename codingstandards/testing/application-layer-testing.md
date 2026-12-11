# Application Layer Testing

- Use Pest for application tests. Put HTTP and browser scenarios under
  `tests/ApplicationLayer/`, grouped by the behavior they verify.
- Use HTTP tests for routing, permissions, CSRF, validation and response
  contracts. Use browser tests when the result depends on interaction,
  accessibility, or client-side behavior. Prefer accessible locators.
- Use a fresh or reset isolated PostgreSQL test database with the application's
  migrations applied. Tests MUST never reset or write to the development
  database. Create the records needed for each test through test fixtures or
  test setup.
- Cover the edition scenario with an end-to-end test. Two novel pages share
  an edition. A reviewer accepts the issue year while the competing claim
  remains visible. Correcting the other source to record the title-page year
  clears the conflict and updates both pages. History retains the original
  revision, decision and evidence.
- Cover an invalid draft that leaves the published revision untouched, a
  rejected unauthorized mutation, and evidence highlighting after source
  offsets shift. Include a non-ASCII passage in the offset scenario.
