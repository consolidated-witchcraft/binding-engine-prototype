# Unit Testing Standards

- Use Pest and follow arrange, act, assert. Each test should verify one
  behavior using fresh inputs. Several assertions MAY describe one outcome.
- Test invariants, boundaries, and expected rejection paths. Prefer observable
  behavior over trivial accessor checks. Use application and integration tests
  for behavior that depends on Symfony, persistence, or BindingEngine.
- Cover resolution policy with distinct candidate sets, repeated evidence for
  the same value, a changed or withdrawn value, and a restored old revision.
  Verify that moving a source span can refresh evidence without reopening a
  decision, and that restored evidence does not silently reactivate it.
- Run the smallest relevant tests first, then broader tests as described in
  `AGENTS.md`.
