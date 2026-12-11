# HTTP and API Standards

- Use Symfony controllers and Twig for pages and forms. Keep write routes
  authenticated, authorized, and CSRF-protected.
- A revision-addressed Dataset download MAY use a Symfony controller with an
  explicit JSON content type and access policy. Preserve BindingEngine's
  portable schema and ensure the export uses the intended published revision
  scope.
- Use API Platform if the project adds a public resource API. Define its route,
  access policy, response contract, and error mapping explicitly. Use input
  and output DTOs instead of serializing Doctrine entities.
- For nested API Platform resources, expose the identifiers needed to build
  item IRIs and declare the URI variable mapping explicitly. Set the item URI
  template on collection and write operations that return a nested item.
- Controllers and API handlers MUST delegate business logic and persistence
  to application services. Use Symfony voters for resource-level permissions.
- Test the endpoint's status, authorization and public payload. Depend on
  wrapper details only when they are part of the documented contract.
