# Frontend Standards

- Render the wiki and forms server-side with Twig. Start with a labelled
  Markdown textarea, a server-rendered preview, and actionable diagnostics.
  Keep core reading, editing, publishing, and review usable without JavaScript.
- Write styles in Sass and compile them to local stylesheets. When the project
  needs client-side behavior, use TypeScript and native Web Components for
  reusable enhancements. Keep the build commands and configuration in this
  repository once assets are introduced.
- Discuss external frontend libraries before adding them. Keep scripts and
  styles local and compatible with the application's Content Security Policy.
- Test responsive layouts and keyboard operation in current Chrome, Edge,
  Firefox, and Safari. Use progressive enhancement where capabilities differ.
- Render saved articles and previews with the same safe Markdown rules.
  Include diagnostic text and identify the affected field or source passage.
- Evidence links MUST address the exact revision. BindingEngine source spans
  use byte offsets. Convert those offsets to UTF-16 code units before applying
  them to DOM text selections. Cover non-ASCII text in editor tests.
