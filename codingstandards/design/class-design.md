# Class Design

- Give each class a clear responsibility. Prefer composition when behavior
  can be assembled from smaller collaborators.
- Encapsulate invariants in the objects that own them. Prefer readonly value
  objects, revision snapshots, and decision records. Use mutable objects for
  explicit lifecycle transitions where they fit the storage model.
- Use names for domain values or limits when the name explains their purpose.
  Prefer sharing a definition when multiple callers implement the same rule.
- Keep pure editorial policy free of I/O and implicit state. Use static
  methods where the operation has no dependencies and reads naturally.
- Prefer a focused public method over making callers navigate internal object
  graphs. Introduce interfaces at the boundaries described in the
  architecture standards.
