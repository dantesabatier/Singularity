# MCP tools

## Connecting Claude Code

Singularity answers MCP over HTTP at `/mcp`, on the address it is served from. With it running, add it once:

```sh
claude mcp add --transport http --scope user singularity http://localhost:8000/mcp
```

`--scope user` makes it available in every project; without it, only in the one where the command runs. Change the port if Singularity is served on another. `claude mcp list` shows whether it connects.

## Tools

Singularity's custom tools are discovered in `src/MCPTools/` and shared by the MCP server and the editor's agent. The Service framework supplies the generic data tools separately.

| Tool | Read-only | Interaction domain | Write effects |
|------|-----------|--------------------|---------------|
| `design_model` | Yes | Selected project model | Returns design guidance without applying it. |
| `generate_subclasses` | No | Selected project and generated bundle | Can overwrite model classes and generated bundle files. |
| `extract_localizables` | No | Selected project bundle | Can overwrite the gettext catalogs under `Resources/`. |
| `save_project` | No | Selected project and generated bundle | Can overwrite generated model and mapping files. |

All four declare `isOpenWorld = false`, published as MCP `openWorldHint: false`. The writing tools retain the conservative `destructiveHint: true` and `idempotentHint: false`: file generation is not merely additive, and repeated calls are not promised to have no additional effects.

`design_model` inherits the same destructive and idempotent defaults, but those hints are meaningful only for writing tools; its `readOnlyHint: true` describes the operation.

`extract_localizables` adds an `extraction` object to the project it answers with. `catalogs` gives, for each language, how many strings were `added` and which ones are still `untranslated`; the development language of the bundle never lists any, because the string itself is what the reader sees. `truncatedFiles` names the files that call `localized_string()` but that `xgettext` could not read in full, usually because of a nested interpolation such as `"{$date->format("Y")}"`. Strings in them may be missing from every catalog.

These annotations describe the catalogue; they do not grant approval, authorize retries or enable result caching. Existing authorization and the agent's write-approval policy still apply. The provider-specific LLM payloads do not include MCP annotations.
