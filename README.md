# AI Translator for Craft CMS

AI-powered content translation for multi-site Craft CMS installations. In-house replacement for the Multi Translator plugin.

## Features

- **Providers**: Claude (Anthropic), OpenAI (GPT) and DeepL behind a single interface — switch in the plugin settings
- **Bulk element action**: select entries in any entry index → "Translate with AI" → choose target sites; translations run as queue jobs
- **Entry sidebar button**: translate the entry you're editing from any other site in one click
- **Per-field buttons**: a small "Translate" button on Plain Text, CKEditor and Redactor fields (shown when editing a non-primary-language site)
- **Utility**: entry counts per section/site plus a "bulk translate a whole section" form (Utilities → AI Translator)
- **Supported content**: entry titles, Plain Text, CKEditor/Redactor (HTML structure preserved), Matrix (recursive, incl. nested Matrix), SEOmatic meta title/description/keywords
- **Draft or direct save**: per action, editors choose whether translations land as a draft (review first) or are saved directly
- **Skip or overwrite**: by default, fields that already differ from the source are left alone; overwrite mode replaces everything
- **Glossary & tone of voice**: brand terms that must never be translated, and free-form style instructions (Claude/OpenAI only)

## Requirements

- Craft CMS 5.0+
- A multi-site install with sites in different languages
- An API key for at least one provider

## Installation

```bash
composer require recranet/craft-ai-translator
php craft plugin/install ai-translator
```

## Configuration

Settings → Plugins → AI Translator:

| Setting | Description |
| --- | --- |
| Provider | Claude, OpenAI or DeepL |
| API key | Supports env vars, e.g. `$ANTHROPIC_API_KEY` |
| Model | Model id for Claude/OpenAI (defaults: `claude-sonnet-5`, `gpt-4o-mini`) |
| Glossary | Terms that must never be translated, one per line |
| Tone of voice | Extra prompt instructions (e.g. "Gebruik informele aanspreekvorm") |
| Default save mode | Draft or direct save (editors can override per action) |
| Overwrite by default | Whether existing translations are replaced |
| Batch size | Max texts per API request |

Grant the **Translate content with AI** permission to the user groups that may translate.

## How field skipping works

Without overwrite, a field is translated only when the target value is empty **or** still identical to the source value (i.e. an untranslated propagated copy). Fields that already differ are assumed to be translated and are skipped.

## Known limitations

- Only entries are supported as top-level elements (Matrix nested entries are handled recursively).
- Table fields are not translated.
- DeepL ignores the glossary and tone-of-voice settings (no prompt support); HTML is handled via DeepL's native `tag_handling`.
- SEOmatic fields inside Matrix blocks are not translated.

## Development

```bash
composer install
composer test
```
