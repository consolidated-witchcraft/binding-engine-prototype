# Exception Handling

- Use specific exceptions for exceptional failures. Treat expected parser and
  vocabulary diagnostics as validation results and present them in the editor.
- Translate a failure only where the application can add meaning or handle
  it. Preserve the originating exception as `previous` when wrapping it.
- Handle recoverable input and concurrency failures at the application
  boundary. Show a safe message and preserve the user's draft where possible.
- Use Symfony's error handling and logging for unexpected failures. Log
  useful context without credentials, private drafts, or other sensitive
  content. Show readers a generic error for unexpected failures.
- Test the observable behavior of a failure path, including relevant state
  changes and the response presented to the user.
