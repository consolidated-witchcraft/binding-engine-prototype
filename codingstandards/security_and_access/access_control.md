# Access Control

- Published wiki articles MAY be read anonymously. Drafts and unpublished
  evidence are visible only to authorized users.
- Editing, publishing, and recording or superseding an editorial decision
  MUST require an authenticated actor with permission for that operation.
  Editing rights alone MUST NOT imply publishing or resolution rights.
- Model permissions as capabilities. Roles MAY group permissions. Use Symfony
  voters to decide whether an actor can perform a capability on a page,
  revision, or review item. Enforce the same decision on every entry point.
- Record the actor and time for publication and editorial decisions. Enforce
  revision visibility on history, evidence links, previews, and Dataset
  downloads, including direct requests to old revision URLs.
