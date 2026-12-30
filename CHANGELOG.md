# Changelog

All notable changes to Singularity are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.16.4] - 2026-12-30

### Changed

- The Assistant is called Singularity, and says so when asked its name.

### Fixed

- The menus in a selected row show their items in the light theme. They were white text on a white background.

## [1.16.3] - 2026-12-30

### Fixed

- The windows that open maximized appear once their page is ready. They showed up empty while it loaded.

## [1.16.2] - 2026-12-30

### Fixed

- The Assistant's message box shows a single border when it has the focus, instead of a second one around the text.

## [1.16.1] - 2026-12-30

### Fixed

- The Editor opens with its panes in place. Until the page finished loading, a pane whose width had decimals took the whole window and pushed the others out of it.

## [1.16.0] - 2026-12-30

### Changed

- Every window has a new look. The toolbar's buttons and segmented controls are neutral instead of blue, so blue is left for the selection and the main action. Tables and panels are flat cards with titles in plain case, menus highlight in gray, and icons are lighter.
- The interface uses the Inter typeface, included with the application.
- The Assistant has its own button in the toolbar and takes the place of the Inspector instead of being one of its tabs. It keeps its own width, can be expanded for a long answer, and names the selected object, which takes you back to the Inspector.
- The Assistant's conversations open as a list grouped by date, where they can be searched, renamed and deleted.
- The Assistant's model is chosen below the message, from a single menu grouped by provider. Changes waiting for your answer stay above the message instead of scrolling away with the conversation.
- The Assistant's answers no longer sit in a bubble; only your messages do. The text keeps a comfortable reading width, and tables and code use the whole panel.
- The Assistant's conversation has the background of the table and the graph instead of the sidebar's gray, so the header of a table stands out in the dark theme.
- The Editor, Mapping and the SQL Schema Viewer open maximized. Restoring one gives it the size it used to open with.

### Fixed

- Bulleted lists in the Assistant's answers show their bullets.
- The row under the pointer stands out in the dark theme, and the bottom bar no longer covers the last pixels of the panes.
- Opening another conversation no longer removes the previous one from the project. It lost its project and disappeared from the list.
- A conversation that already existed keeps the title, the provider and the token count of what is sent in it. Only its messages were saved, so a new conversation stayed untitled and could go back to another provider.

## [1.15.4] - 2026-12-29

### Fixed

- Tables in the Assistant's answers no longer split words and numbers across lines. A table wider than the conversation scrolls sideways.

## [1.15.3] - 2026-12-29

### Fixed

- A search by a parameter of the URL finds values with an apostrophe, a quote or an ampersand. `?name=O'Brien` searched for `O&#039;Brien`. Service 1.22.0 is required.

## [1.15.2] - 2026-12-29

### Fixed

- Saving a project without a `src/Delegate.php` no longer makes its service public. The file Singularity adds installed `PublicAccessPolicy`, so a project that required sign-in stopped asking for it. A public project whose delegate was missing has to set the policy itself.

## [1.15.1] - 2026-12-29

### Fixed

- A long question or an image counts toward the context limit of the conversation, so the Assistant summarizes in time.
- When the model fails to write the summary of a conversation, the Assistant waits until the conversation grows before asking again. It asked, and paid for it, on every message. The reason is written to the log.

## [1.15.0] - 2026-12-29

### Added

- **Context Limit** in Preferences, under **LLM Providers**: the tokens a conversation may reach before the Assistant summarizes its oldest messages. It could only be changed in the preferences file.
- Preferences reopens at the last section used. It always opened at **General**.
- The desktop app has a context menu in text fields: spelling suggestions in Spanish and English, **Add to Dictionary**, and Cut, Copy, Paste and Select All. Selected text elsewhere can be copied from it. Windows and Linux download the dictionaries the first time.

## [1.14.0] - 2026-12-29

### Added

- The Assistant summarizes the oldest turns of a conversation once its context passes 100,000 tokens, and continues from the summary. The conversation still shows every message. The `llmMaximumContextTokens` preference changes the limit, and `0` turns it off.

### Changed

- Windows releases use an MSI installer. Installing a later one replaces the version already installed.
- The desktop app identifies itself to Windows as `com.sabatiersoftware.singularity`.
- The executable of the desktop app is `SabatierSingularity`. Windows took `Singularity.exe` for the video game of that name and started Xbox Game Bar with it, which opened a window and closed it at once.
- **Extract Localizables…** and `extract_localizables` write the catalogs of the project: the languages its `Info.plist` declares in `CFBundleLocalizations` and the ones it already has a catalog for. They used to write English and Spanish whatever the project declared.
- Existing localization catalogs count only when their language entry is a directory.

### Fixed

- The Assistant works with the OpenAI models offered by default. Their endpoint is now `https://api.openai.com/v1/responses`, because OpenAI's reasoning models refuse tools through Chat Completions. If you already saved your providers, change the endpoint in Preferences.

### Removed

- The requirement of the `gettext` extension, here and in the `composer.json` of the projects it generates. Foundation reads the catalogs without it.

## [1.13.1] - 2026-12-24

### Fixed

- **Extract Localizables…** and `extract_localizables` no longer fail on the extraction that follows the first translation with an accent. The catalogs they create declare UTF-8, and the ones already created without it are repaired.

## [1.13.0] - 2026-12-24

### Added

- The Assistant asks before it writes. Every tool that is not read-only waits: creating, changing or deleting something, saving the project, generating its classes, extracting its localizables, running a job and purging the history. Each call is shown in the conversation with what it would do, and runs only when you accept it. Deleting also tells what goes with the object. Rejecting a call, or sending another message instead of answering it, changes nothing.

## [1.12.0] - 2026-12-24

### Added

- `extract_localizables` answers with what it did: how many strings it added to each catalog, which ones have no translation yet, and which files `xgettext` could not read in full, whose strings may be missing.

## [1.11.0] - 2026-12-24

### Added

- The `extract_localizables` MCP tool does what **Extract Localizables…** does in the editor's menu, and takes the languages to extract. The Assistant can use it too.

## [1.10.0] - 2026-12-22

### Added

- OpenAI comes among the providers of a fresh install, with GPT-6.3 Astra, GPT-6.2 Sol and GPT-5.4-mini. It needs its own API key in Preferences, and Anthropic stays the default.

### Changed

- Dictation uses `gpt-transcribe` unless another model was chosen in Preferences. OpenAI shuts down the previous default, `gpt-4o-mini-transcribe`, on February 26, 2027. Requires `sabatier/service` 1.19.1, which names the language the way that model reads it.
- The Anthropic provider offers Opus 5.6, Sonnet 5.6 and Haiku 5.5, and a fresh install starts on Opus 5.6. A provider list already saved in preferences is kept.

## [1.9.2] - 2026-12-22

### Changed

- With Anthropic, the Assistant caches the conversation as well as its tools and instructions, so each turn of an answer reads what was already sent at the cached price. A `cache_control` among the provider's options replaces the default.
- When the Assistant reaches the limit of turns or tool calls, it answers with what it found and what was left undone, above the notice of the limit, instead of showing the notice alone. Requires `sabatier/service` 1.19.0.

### Fixed

- When the Assistant writes a tool call it cannot parse, or a query with more or fewer values than it needs, it is told what is wrong and can correct it, instead of its answer ending there or resting on the wrong rows. Requires `sabatier/service` 1.19.0.

## [1.9.1] - 2026-12-22

### Changed

- The AI section of Preferences is now two: LLM Providers and Dictation.
- Switching sections in Preferences fades the new one in, unless the system asks for reduced motion.

### Fixed

- When the Assistant misspells an attribute or an entity, it is told which one and can correct it, instead of its answer ending there. Requires `sabatier/service` 1.18.0.
- When the model ends its turn without an answer, the Assistant says so instead of showing an empty message. Requires `sabatier/service` 1.18.1.

## [1.9.0] - 2026-12-21

### Added

- The Assistant's send button becomes a stop button while it waits for an answer. Stopping puts the message and its images back in the input field, and a notice says that the request may still finish on the server.

### Changed

- The dictation language is chosen from a menu in Preferences, with automatic detection first, instead of typed as a two-letter code. A code saved before that the menu does not list stays available.

### Fixed

- Losing the connection while the Assistant answered left it in "Thinking…" with the message gone. The reason is now shown, and the message and its images return to the input field.
- Copying or editing a message of an Assistant conversation no longer brings blank space before and after its text.
- An Assistant answer was lost when any of its changes to the model had been refused, such as an attribute with an invalid name, and so were the changes that followed it. The Assistant can now correct the change and go on.
- A question to the Assistant is stored before it is answered. When something breaks along the way, the conversation keeps what had been done until then and says what went wrong, instead of leaving the changes in the model and no trace of who made them.
- The images of a stored Assistant conversation are shown when it is opened again, and their files are deleted with it.
- When a provider cuts an Assistant answer short, the changes it was still writing are no longer applied to the model. Requires `sabatier/service` 1.16.1.
- Images attached to an Assistant message reach every provider; those with an OpenAI-compatible API used to answer without seeing them.

## [1.8.0] - 2026-12-21

### Added

- Each Assistant answer shows the tokens its run used, in total and split into input and output. They are stored with the conversation, so they are still there when it is opened again. Answers from before this version show none.
- The token line of an Assistant answer says how much of its input the provider read from and wrote to its prompt cache, when it used it: `4,120 tokens · 3,900 input (cache: 2,800 read, 900 written) · 220 output`.
- A dictation that could not be transcribed is kept, and the microphone button tries it again; Esc discards it. A transcription under way can be cancelled the same way.
- The dictation API key can be removed in Preferences.
- Help explains the options the whisper.cpp server needs to transcribe dictations.

### Changed

- The names of the selected entity's attributes and relationships travel with a dictation, along with those of the project's entities, so they come back spelled as in the model.
- Esc cancels a dictation wherever the focus is, not only in the message box.
- A transcription service that does not answer is given up on after two attempts of two minutes, instead of four of five.
- Changing the dictation endpoint to another server removes the saved API key, which used to be sent to the new one.
- The model titles a new conversation from its first question and answer, instead of using the whole first message as the title. A title you typed is never replaced.

### Fixed

- Disconnecting the microphone while dictating left the Assistant transcribing forever; what was recorded until then is now transcribed.
- Clicking the microphone again while the permission was being asked for could start a second recording and leave the microphone open.
- Focusing a control in the off-screen panel of the Welcome window can no longer scroll the view out of place.
- In the Welcome window's template, the upload size menu no longer overwrites the window's title with its last option. The title was already drawn by then, so nothing looked different.

## [1.7.1] - 2026-12-14

### Fixed

- The Editor's Navigator and Inspector expand on their own: showing one no longer shows the other when it was collapsed too, and each returns to the width it had before it was collapsed, taking the space from the content in the middle.

## [1.7.0] - 2026-12-10

### Added

- The AI providers in Preferences can be reordered by dragging them by their handle. The Assistant's model menu lists them in the same order.

### Changed

- The project's badge chooses its letter by the project's color, not the appearance: white, like the model's icons, and dark on a light color, so it stays legible whatever color the project is given, and changes as soon as the color does. The project list of the Editor's switcher draws it round, like everywhere else.

## [1.6.0] - 2026-12-10

### Changed

- Every window shows the app's icon at 16 pixels in its top-left corner, as Windows does, where the Editor, Mapping and the SQL Schema Viewer used to show it at 24; About no longer repeats it above its own. On macOS the corner belongs to the window buttons: the icon is hidden there and the title bar leaves them room.
- Singularity's icon is white on the blue of the model's entities: the relationship that draws the S leaves the edge of one entity and reaches the edge of the other, in two equal arcs. Up to 48 pixels it is drawn without the entities' header bands, so it stays legible in the taskbar and the browser tab. On macOS it sits on the system's icon grid, with its margin and shadow.
- The model's icons name what each object is, never its data type: E Entity and C Composite Type; A Attribute, R Relationship and F Fetched Property; F Fetch Request, I Fetch Index and U Uniqueness Constraint; K Access Control and G Role; C Configuration. Each family has one color, in light and dark appearance. They are flat, drawn by the app instead of images, and turn white on a selected row. A fetch index under its entity is outlined.
- The Attributes, Fetched Properties and composite type tables no longer repeat the type as an icon beside the Type column. In Relationships, an arrow before the destination shows a to-one relationship with one head and a to-many relationship with two.
- The project's color badge is round, so it no longer reads as a model icon. The breadcrumbs of the Editor, Mapping and the SQL Schema Viewer start with it, and the model follows as M, in place of a folder and a database.
- With nothing selected, the Editor and its inspector read No Selection, as Xcode does. The Editor no longer shows the project's name, its model's counts and an Add Entity button, which stays in the menu; the inspector, in the Editor and in Mapping, no longer asks you to select something.

## [1.5.0] - 2026-12-09

### Changed

- With nothing selected, the Editor shows the project's name, how many entities, composite types, fetch requests and configurations its model has, and an Add Entity button, instead of an empty pane.
- An empty Assistant conversation offers suggestions that fill the message box, and the message box asks you to describe a change to the model. The status label appears only while the Assistant is working or after a run.
- The version badge in About uses the app's accent color.
- The navigator works from the keyboard: the arrow keys move between items, Right and Left expand and collapse an entity or move to its parent, Home and End jump to the ends, and the selection follows the focus. Screen readers announce it as a tree.
- In the navigator, an entity's subentities come first and its fetch indexes after them, drawn apart so the two no longer read as one list. The section header reads Fetch Requests.
- Recent projects on the Welcome window are buttons you can reach with Tab and open with Enter. Change Color moved into each project's ⋮ menu.
- Each Entity Type in the inspector explains what it is for: a plain managed object, the account that signs in, a role that groups authorizations, or an authorization.
- The model graph highlights the selected entity and brings it into view. When it opens with no saved zoom, or with the model out of view, it fits itself to the window.
- The model graph and the SQL Schema Viewer share one toolbar: Zoom In, Zoom Out, Fit to Screen and Center View, plus Auto Layout in the graph.
- The SQL Schema Viewer opens fitted to the schema. Fit to Screen replaces Reset Zoom. A Find table field moves to a table and highlights it with the tables its foreign keys connect it to; clicking a table does the same, and clicking the background clears it.
- Text sizes follow one scale across every window: 11, 12, 13, 15 and 20 pixels for the interface, 24 and 32 for titles. No text is smaller than 11 pixels.
- About says Singularity is built with the Sabatier stack it generates.
- Singularity has its own icon: two entities joined by a relationship that draws an S. It replaces the placeholder in every window, the browser tab, and the Windows and macOS app icons.

### Fixed

- The Assistant's empty state was removed as soon as the panel loaded, so an empty conversation showed a blank pane.
- Keyboard focus can no longer reach the hidden panel of the Welcome window, which shifted the view halfway between Recent Projects and Create New Project.

## [1.4.0] - 2026-12-09

### Changed

- Create New Project offers three security profiles, Public API, Web app and Hardened, and a Customize panel to change any single option: sign-in, the browser features the service's pages may use (camera, microphone, location, screen capture, payment, fullscreen), CORS origins, framing, a strict content security policy, HTTPS only, rate limiting, safe retries, and the size and types of uploads.
- A new project's `.env` writes out every security setting, the framework's defaults included, so it shows what the service does. Its Permissions-Policy lists each browser feature, so screen capture and payment are now blocked unless you allow them, and fullscreen is allowed unless you block it.
- A CORS origin of `*` turns credentials off, because browsers refuse a credentialed response to a wildcard.

### Fixed

- The generated `Delegate.php` of a project that requires sign-in no longer imports `PublicAccessPolicy`, which only an open project uses.

## [1.3.3] - 2026-12-08

### Fixed

- When loading a page, an action or a popover fails, the alert shows the reason the server gave instead of a generic title.

## [1.3.2] - 2026-12-08

### Changed

- A failed dictation shows the exact reason in the alert, as the browser or the server reported it, instead of a message that guessed at the cause.

## [1.3.1] - 2026-12-07

### Changed

- A dictation that fails, whether the microphone cannot be opened or the transcription service refuses the recording, is reported in an alert instead of in the conversation.
- The dictation button is disabled while dictation points at OpenAI without an API key, and its tooltip says to set it up in Preferences.

## [1.3.0] - 2026-12-07

### Added

- Messages to the Assistant can be dictated. The microphone beside the input field records until it is clicked again, and the transcript lands in the input field for review instead of being sent; the project's entity names travel with the recording so they come back spelled as in the model. Recordings are transcribed by any service that answers OpenAI's transcription API — OpenAI's own, or a local whisper.cpp or speaches server — set under Dictation in the AI section of Preferences.

## [1.2.0] - 2026-12-07

### Added

- Preferences has an Appearance section: Singularity follows the operating system's light or dark appearance, or stays in the one chosen. The change applies at once to every open window, including the title bar and the native dialogs of the desktop app.
- A light theme, which covers the editor, the graph, the SQL Schema Viewer, code previews and the Help book.

### Changed

- Preferences shows one section at a time, picked in its sidebar, with each section's settings grouped in a single list. The theme is chosen from three previews, the sidebar confirms each save, the Projects section carries one warning instead of two, and the AI section marks the default model with a check.
- Secondary text, links, accent colors and filled buttons meet WCAG AA contrast in both themes, and the light theme draws content on white with gray chrome around it. Bootstrap's own colors follow the theme instead of its stock palette.
- Tooltips appear on hover and on keyboard focus, and disappear on click, instead of staying until the pointer leaves. A tooltip's text follows its control when that text changes, and an icon-only button whose only label was its tooltip is now announced by that label.

## [1.1.0] - 2026-11-30

### Added

- The Assistant draws a tool's interface beside its answer, as an MCP host does. The interface runs in an opaque-origin iframe under the CSP it declares, can call the read-only tools, and an older conversation is drawn with what the tool answered then, without running it again.
- A run that ends on a provider failure or a deadline offers Retry, which continues over the stored history instead of adding the question again — retrying used to mean typing it again, and every copy added to the tokens of every later request.
- A failed run says what the provider reported, not only that it failed.
- The notice of an interrupted run is stored with the conversation, so it comes back with its Retry after the application is closed and reopened, until a run completes.

### Changed

- Singularity requires `sabatier/service` 1.11.0 or later.
- `phpcs.xml`, `phpstan.neon` and `.php-cs-fixer.dist.php` are gone. Psalm,
  Rector and PHPUnit are the tools this project uses; the other three
  configured linters nothing ran, and a contributor who took them at face
  value got findings no review would ask them to act on.
- The in-editor AI is called the Assistant everywhere. The sidebar tab said
  "Chat" while the help, the welcome page and Preferences said "AI Copilot",
  so one feature read as two. Its actions moved from `/chat` to `/assistant`
  (`/assistant/retry`, `/assistant/apps`, `/assistant/apps/call`), and the
  preference that remembers the open sidebar tab is now
  `editorAssistantEnabled`: an editor that had the tab open starts on the
  Inspector once.
- The Assistant is explicitly told that `Property` is abstract and must not be created directly; it should create an `Attribute`, `Relationship` or `FetchedProperty` instead.

### Fixed

- Reordering properties in the editor keeps the attributes' default values. Dragging a property reassigned the entity's whole property set, which re-applied every attribute's values onto itself; an attribute whose default needs no "Set Default" checkbox — integer, decimal, boolean — came out of the move with its default cleared.
- The Assistant works with Gemini 3 tools. Gemini signs each tool call and rejects a request whose calls come back unsigned, and a conversation rebuilt from the store — a retry, or a new message after a tool call — sent them without the signature, which is now stored with the call.
- A model request is no longer cut off at 60 seconds.
- PHP sources check out with LF on every platform. `* text=auto` left the
  decision to the platform, so on Windows a fresh clone received CRLF and
  `PropertyBlockTest` compared a CRLF heredoc against the LF the generator
  emits — one failing test on the first run, for Windows contributors only.
- The Electron directory is named `Electron`, as `.gitignore` and the
  documented `cd Electron` always assumed. It was committed lowercase, which
  matches neither on a case-sensitive filesystem: `npm install` there left
  `node_modules` untracked rather than ignored, and the documented command
  failed outright on Linux and macOS.

## [1.0.1] - 2026-09-26

### Changed

- The Anthropic provider offers Opus 5, Sonnet 5 and Haiku 4.5, and a fresh install starts on Opus 5. A model already chosen in preferences is kept; this is the list a provider carries before anyone edits it.

### Fixed

- Generated projects require the stack from Packagist. Every `composer.json` Singularity emitted named the three packages by relative path, so a generated project resolved only on a machine with the stack checked out beside it.
- `Info.plist` reports the released version. It still read `0.7`, the version this carried while it was a private project, through the `1.0.0` tag.

## [1.0.0] - 2026-09-18

Singularity has been developed since 2023 and shipped as an Electron application at bundle version 0.7. This changelog starts here rather than reconstructing that history: the entries below describe what the editor does, and then record the identifiable work of the current cycle — the mapping model editor, the copilot, the security scoping, and the fixes found while covering the tree — grouped by the area they touched rather than listed chronologically.

### Added

- The model editor: entities, attributes, relationships, fetched properties, fetch indexes, uniqueness constraints, fetch request templates, configurations and composite types, edited against Singularity's own object graph and saved back to the project's `.mom`.
- Project scaffolding. Creating a project emits the whole bundle — `Info.plist`, `composer.json`, the HTTP and CLI entry points, the application delegate, the `.mom` model, and a `.env` carrying the database settings and, if JWT was asked for, a freshly generated signing key. Managed-object subclasses are generated from the model on demand, and regeneration preserves hand-written code.
- Access control on the model. Roles, entity-level controls, and attribute-based conditions travel with the property they guard, so the REST surface and the MCP catalogue a generated project exposes enforce the same rules without either being declared twice.
- The AI copilot: conversations, messages and tool calls persisted as managed objects with token accounting on the conversation, over any configured LLM provider, with per-provider generation options and the model switchable mid-conversation.
- MCP tools for driving the editor from an agent — `design_model`, `generate_subclasses` and `save_project` — with titles and descriptions localized from the tool vocabulary.
- The mapping model editor, for the migrations inference cannot express. The screen opens on a pair of model versions the programmer has already declared and seeds itself from what inference works out, so what is left to do is only what inference could not say; when it can express nothing at all, it names the entity that stopped it. It decides the mapping type the two sides imply, the version hashes, and the property names as menus rather than free text, and it reports the destination attributes no map covers. A generated mapping model file can be deleted along with the map.
- Explicit model versioning. Every save used to overwrite the single model file, so only one version of a model existed at a time — while a custom migration is by definition a pair of versions, and the source has to come from somewhere the store cannot supply, since the SQL store stays on the programmer's machine while the model travels to the server. Freezing a version is now its own act, because deciding to migrate is the same decision; saving stays saving. The frozen version takes a numbered name and the work in progress keeps the package's own.
- Scaffolding for the Apache configuration. A new project received every file it needed to run except the `.htaccess` that routes requests into `index.php`, which the programmer had to write by hand without a reference before the generated application would answer anything. `HtaccessFileWriter` emits it with the rest, and unlike the checked-in example it can point `error_log` at the project's own `Library/Logs/errors.log`, because it knows the bundle's absolute path — and it creates that directory first, since Apache does not create directories and a path it cannot write to fails silently, costing the log exactly when it is needed. A configuration the developer has already tuned survives a later scaffolding.
- Advisory MCP annotations on the editor's own tools, declaring each one's effect and whether it reaches outside the application's data.
- Opt-in Anthropic prompt-prefix caching, enabled in the provider factory.
- Run outcomes reported to the chat panel. A run that stops on an iteration cap, a deadline, a budget or a refusal now says so, and a tool result that arrived without the text round that would have carried it is preserved rather than dropped.
- The unit testing infrastructure and the first tests. Singularity was the only project in the stack without any; the scaffolding follows Service's layout with CoreData's strict flags, so a warning cannot go unnoticed. Two support cases carry the recipes — a temporary directory with recursive teardown, and an in-memory CoreData stack over the app's own model.
- `ARCHITECTURE.md`, covering what Singularity adds over the framework: bundles and transactions, the code generation pipeline and how regeneration preserves hand-written code, model versions and migration, the frontend, the copilot and its MCP tools. It defers to Service, CoreData and Foundation for what they already document, and the README points there rather than at `CLAUDE.md`, which is agent instructions.
- `AGENTS.md` and `CLAUDE.md` point at [Foundation's `CONVENTIONS.md`](https://github.com/dantesabatier/Foundation/blob/master/CONVENTIONS.md) for the mechanical conventions shared across the stack, by absolute URL rather than as a vendored copy — four copies of one checklist drift, and then nobody knows which is authoritative. `src/` satisfies every rule that document can be searched for, with one exception written down rather than left to be rediscovered: `#[Outlet]` properties are uncached on purpose. The document requires a public computed property to reflect current state on every read, so caching one makes it stale, which is exactly the Outlet contract and the reason `??=` does not belong on them.
- The MIT `LICENSE.md` the Composer manifest had always declared.

### Changed

- Installation-specific configuration is out of the repository. `.env` and `.htaccess` carried values belonging to one machine — database credentials, and an absolute `error_log` path — and are now untracked, with `.env.example` and `.htaccess.example` documenting every setting a fresh clone has to fill in. `Library/Logs/` is gitignored but has to exist before Apache can write into it, so a `.gitkeep` holds the directory.
- A store is migrated when the map is ready, not when the model changes. Editing a model emitted it to disk, which left the store one version behind and asked Core Data to migrate on the next request — before any map existed for that pair of versions. A change inference could not express failed there, and the project stopped opening while the map that would have covered it was still being written. Saving now records the emitted model as the one the store holds, so the two agree and nothing migrates; handing the store over is a separate act.
- The mapping editor's action is Upgrade.
- Grouping in the chat panel. The agent loop persists one message per round, so a reply that queried three times rendered as three separate "Used 1 tool" blocks; consecutive text-less assistant messages now fold onto the next message carrying text, and the panel shows one "Used 3 tools" group. Both render paths do it — Latte paints the persisted history on load, and the controller appends after a send.
- The relationship inspector warns when a relationship has a destination but no inverse, inline under the Inverse selector and as an icon on each affected row of the relationships table, since the object graph is left without the back-link Core Data relies on to stay consistent.
- A typed entity warns about the interface-required properties it still lacks, computed from the same `reservedPropertyNames` the subclass writer uses.
- Schema name resolution is cached.

### Removed

- The ordering hint on the Relationship view.

### Fixed

**The model editor**

- A many-to-many can no longer be marked ordered. The order of a to-many is kept in a column on the destination table, so it can only exist when the inverse is to-one; a many-to-many lives in a correlation table that has no such column, and asking the SQL store to fault one ordered crashed while rendering the inspector — `AccessControl.roles` was marked ordered, so every attempt to read it failed. `Relationship` answers `canBeOrdered` from the inverse's cardinality, `validateIsOrdered` refuses the flag when the answer is no, and the checkbox is disabled.
- An entity type change persists. The Entity Type radios sat outside the inspector `<form>`, so the autosave never submitted them and clicking a type silently did nothing.
- Saving a `ModelMap` no longer raises `Call to undefined function`. `preg_replace("/\s+/", "", $this->name)` is not a callable, so the pipe operator evaluated it and then tried to invoke the result as a function — every save of a `ModelMap` failed, and 39 tests errored with it. The replacement is wrapped in a closure so the piped value is its argument.
- `position` sorts ascend. Foundation corrected `SortDescriptor::compareObject`, which had been multiplying the spaceship result by `-1` for an ascending descriptor; every `position` sort here had been written against that behaviour, passing `ascending: false` to obtain what was effectively ascending order, and so began sorting descending once Foundation was right. The compensation is gone rather than re-inverted.
- Assigning a preset role in the role popover works, and a role is unassigned from an access control rather than deleted.
- Disabled access controls are skipped during generation.
- A generated project gets a valid Composer name and bundle identifier, through `slug()`.

**The copilot**

- The design assistant can perform the writes that are its job. The framework began denying every state-changing tool call unless an `LLMExecutionPolicy` approves that concrete call, and `EditorController` built the agent without one, so a run stopped at `writeApprovalRequired` as soon as it tried to create an entity. The policy enumerates the editor's writes by name rather than accepting any, so a tool added to the catalogue later arrives denied and the decision to admit it is made then. `design_model` only reads — it finds the project and returns instructions and an output format without touching the context — so it declares itself read-only, which also restores its run cache; `generate_subclasses` and `save_project` do write and stay that way.
- `design_model` authorizes the entity and narrows the fetch before reading, the way every read tool in the framework does. It built the project's `FetchRequest` and executed it without the first two guards, the only read tool in the editor departing from the pattern. This is a convention fix, not an exposure: this version of Singularity has no users and no login — it opens as a desktop editor, so the delegate installs `PublicAccessPolicy` and both guards return immediately, and with no authenticated subject there are no rows to narrow. It is corrected anyway, because the editor generates Sabatier projects and the code of its own tools is the reference for how one is written.
- Selecting a conversation has an effect. The client sent `PATCH /Project {objectID, selectedConversationID}`, but the relationship is named `selectedConversation`; `PersistentSpace` dropped the unknown key, answered `200`, and the client reloaded into the conversation it started from.
- The new conversation button works. Creating one posted a `model` field that `Conversation` has no attribute for, so `PersistentSpace` failed KVC validation and answered `500` — and the response was discarded by a bare `if (!response.ok) return`, which is why the button appeared inert with nothing surfaced.
- A failed conversation request is surfaced instead of swallowed. All three conversation methods bailed out on `if (!response.ok) return`, making a failing request indistinguishable from a dead button; that is how the `500` above went unnoticed, with the service reporting the exact reason and the client throwing it away.
- An LLM error is visible on the first message of a new conversation. The panel rendered `#chat-messages` only once a conversation was selected, and every render path starts by looking that container up and returns silently when it is missing — so both the optimistic user bubble and any error bubble were built and then discarded.
- The chat model picker shows a model the conversation's provider actually has. The panel took its provider from the conversation but its model from the global preferences, so with a conversation pinned to one provider and the preference holding another's model, the picker listed the provider's models while the label read the other's and the active dot sat on a hidden option, leaving nothing visibly selected.
- Deleting the provider that held the default no longer leaves the preference dangling. The default was reassigned only when another provider remained, and it picked the first one even if that provider had no models; it now picks the first remaining provider that has models, and clears both preferences when none do, so the chat falls back to its own defaults rather than a stale identifier.
- The LLM provider modal is outside the form it was nested in.

**Documentation**

- The predicate syntax page promises what the parser does, verified against it. `LIKE` was documented as a wildcard match with `?` and `*`; it compares the whole string literally and expands no wildcard in either syntax, which is what makes an exact-looking `LIKE` find a value holding a literal `%` or `_` — common in SKUs and folios — and what keeps the in-memory and SQL evaluations agreeing. The page now points at `BEGINSWITH`/`CONTAINS`/`ENDSWITH` for a substring search and `MATCHES` for a pattern. The modifier list offered `[l]`, `[cl]`, `[cdl]` and `[cdnl]`; only `[c]`, `[cd]` and `[cdn]` exist, and `StringPredicateOperator` rejects the locale-sensitive option outright. A Known limits section covers four constraints that were undocumented and read as bugs otherwise: a leading parenthesis always opens a predicate group, a reducing operator cannot follow a flattening one, a collection operator needs a Foundation collection rather than a native array, and `@sum` has to come last in a key path inside a predicate.
- The README opens with the work the reader recognises — declaring routes and controllers in every project, then declaring all of it again, permissions included, to expose the same data to an agent — rather than by naming the stack, which answers a question not yet asked. MariaDB is listed among the requirements, which `.env` had required all along, and the claim that routes exist the moment a controller is defined is corrected to the custom-responder case it actually describes. A new section documents the observability both frameworks ship and neither documented: `Predicate::$debugDefault` prints a compound predicate as the tree it parsed into, and `SQLCore::$debugLevel` is a six-step scale from the raw statement to the engine's execution plan.
