# Miscellaneous Standards

- End text files with a newline.
- Article slugs MUST be unique, lowercase, at most 100 characters long, and
  use ASCII letters, digits, hyphens or underscores. Separators cannot be
  consecutive or appear at either end. Treat the slug as a route identifier.
  Use an application identifier for relationships that must survive renaming.
- Use named arguments when the argument name makes a call clearer. For
  external dependencies, use them where parameter names are part of the
  supported contract.
- Use consistent names for interfaces and enums within each package. Follow
  existing BindingEngine names when calling its APIs.
