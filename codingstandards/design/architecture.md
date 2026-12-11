# Architecture

## Application boundary

The Symfony application owns the wiki's storage, editorial workflows, access
control and presentation. It uses BindingEngine's public APIs to extract and
validate assertions, create projections, detect conflicts, and construct
portable datasets. Keep BindingEngine configuration in the application and
avoid reproducing its extraction or conflict algorithms.

## Application layer

- Controllers MUST handle routing, validated input, authorization, and
  responses. Delegate publishing, resolution, and propagation to application
  services.
- Use input DTOs for mutations. Present data to Twig or external consumers
  through explicit view models or output DTOs.
- Symfony MUST inject service dependencies. Use interfaces for persistence,
  other external dependencies, and contracts that cross package boundaries.
  Concrete application services MAY be injected directly.

## Domain and application services

- Keep content identity, revision identity, claim occurrence identity,
  semantic slot identity, and editorial decision identity distinct.
- Published revisions, addresses of reviewed evidence, and recorded decisions
  MUST be immutable. Store subsequent corrections, decisions, or workflow
  transitions as new records. The current published-revision pointer and
  derived read models MAY change.
- Enforce invariants where the data and behavior are owned. A draft can retain
  invalid markup with diagnostics. Published derived state MUST come from
  validated revisions.
- Resolution policies SHOULD accept explicit inputs and return a decision or
  transition with a reason. Keep policy logic free of HTTP, Twig, and database
  access so it can be tested and reused.
- Compare changes in candidate values separately from changes in the current
  evidence locations. A source span can move without reopening a decision.
  If an edit changes the set of distinct values under review, record why the
  affected decision needs review. A later edit MUST NOT silently reactivate it.

## Infrastructure

- Repositories and persistence adapters own database queries and transaction
  mechanics. Application services coordinate use cases through those adapters.
- Updating the published revision, active claims, affected review state, and
  derived article data MUST have a consistent commit boundary.
- Use synchronous propagation for the prototype. One edit can affect multiple
  articles through a shared entity such as an edition. Readers should see a
  consistent published result after the edit commits.
