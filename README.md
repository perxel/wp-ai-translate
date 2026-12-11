![Perxel AI Translate](.wordpress-org/banner-1544x500.png)

<img src=".wordpress-org/icon-256x256.png" alt="Perxel AI Translate" width="110" align="right">

# Perxel AI Translate

**Free and open source.** A WordPress plugin that bulk-translates your **WPML**
content with an AI model of your choice, through
[OpenRouter](https://openrouter.ai/) or [Anthropic](https://www.anthropic.com/).
You pay the provider directly for model usage - there is no plugin fee, no subscription, and no WPML AI translation
credits are spent.

> By [Perxel](https://perxel.com/). Licensed GPL-2.0-or-later. On the
> WordPress.org plugin directory as `perxel-ai-translate`.

## Cheap enough to translate a whole site

On one production site - roughly **1,000 posts, ~2.8 million words** - a full
translation pass (titles, content, ACF fields, Rank Math SEO meta, taxonomies
and featured images) cost **under $5** in OpenRouter usage. Putting the same
content through WPML's own AI translation would have cost on the order of
**600x more**.

The exact number is entirely down to the model you choose - the model is a
setting, never hard-coded - but a current Gemini Flash class model is more than
good enough for normal web content and runs at a few cents per thousand words.
Every run shows a cost estimate before it starts and records what it actually
spent.

## Screenshots

### Dashboard
![Dashboard](.wordpress-org/screenshot-1.png)

How to start a translation, all-time run and word totals, and recent runs.

### Translation screen
![Translation screen](.wordpress-org/screenshot-2.png)

Destination language, model and rates, what to translate, and a per-post plan
with a cost and word-count estimate before anything runs.

### Settings
![Settings](.wordpress-org/screenshot-3.png)

Your OpenRouter key and model, batching and glossary options, and which
companion plugins (ACF, Rank Math, WPBakery) are detected.

### History
![History](.wordpress-org/screenshot-4.png)

Every run with its languages, model, post count, warnings or errors, word
volume and cost.

## What it does

- A **Tools → AI Translate** admin area: Dashboard, History, ID lookup and
  Settings, plus a Translation screen and a live Run screen reached mid-task.
- Pick posts with a **Perxel AI Translate…** bulk action on any
  WPML-translatable post type, or the *Translate this page* toolbar item while
  editing a single post. Both land on the same Translation screen for exactly
  those posts - there is no persistent, accumulating list.
- The Translation screen takes a destination language and a data selection and
  shows a cost / word-count estimate before anything runs. Costs display in USD,
  or in VND on sites whose WPML default language is Vietnamese.
- Press **Translate and apply**. Each post is translated and written straight
  into WordPress as a WPML translation - review it in the normal editor. Close
  the tab any time; reopen the run and press **Resume** to carry on where it
  left off.
- The AI model is a setting: pick OpenRouter (any model id; *Test model* pulls
  its live pricing) or Anthropic (a Claude model id; prices come from a built-in
  table you can edit). Each run snapshots the model id and
  rates so historical costs stay correct.
- Translates: title and slug, excerpt and content (HTML and page-builder
  shortcodes such as `[vc_row]` are preserved - only the readable text is sent),
  ACF text / textarea / WYSIWYG fields including nested Groups, Repeaters and
  Flexible Content, Rank Math and Yoast SEO fields, block-editor content (Nectar Blocks and custom ACF/SCF blocks included), taxonomy terms (translated into new terms linked through WPML,
  with their slugs, descriptions and Yoast meta), internal links in the translated content
  (pointed at the translated pages), and the featured image.
- **Faster batched requests** (on by default) sends several short posts per
  model request; turn it off to translate one post per request.

## Works with Perxel WP MCP

With [Perxel WP MCP](https://perxel.com/) active as well, AI assistants
connected to your site (Claude, ChatGPT, Claude Code, the plugin's own chat)
can use this plugin as a set of tools, as the logged-in user:

- see the site's languages and which posts are translated, missing a
  translation or outdated (the original changed after it was translated);
- estimate what translating some posts would cost, without spending anything;
- start a translation (administrators only, switched off until an
  administrator turns it on in Perxel WP MCP's Abilities): a spending limit
  (`max_cost`, in USD) is required, the request is refused when the estimate is
  above it or the API key has too little credit left, and the run stops itself
  at the limit;
- follow, cancel or resume those runs. Every run is in **History** like any other.

New translations are created as drafts, as from the admin screens.

## Background runs need WP-Cron

A translation started by an AI assistant runs in the background, with no
browser open, in short steps scheduled through WP-Cron. For steady progress,
call `wp-cron.php` from a real server cron every minute (and optionally set
`DISABLE_WP_CRON`); without one, WP-Cron only runs when someone visits the
site, and an assistant checking on the run counts as a visit. Runs started from
the admin screens work as before.

## Requirements

- WordPress 6.2+, PHP 7.4+
- WPML (Multilingual CMS or higher) with at least two active languages - the
  plugin stays inactive without it
- An [OpenRouter](https://openrouter.ai/) or [Anthropic](https://www.anthropic.com/) account and API key

## Tested with

- WordPress 7.1
- WPML 4.9.7
- Secure Custom Fields 6.9.5 (and Advanced Custom Fields)
- Rank Math SEO 1.0.277.2 / Rank Math SEO PRO 3.0.82
- Yoast SEO 29.0
- WPBakery Page Builder 9.0.1

## Install

From the WordPress.org directory (once listed): **Plugins → Add New**, search
for "Perxel AI Translate", install and activate.

Or install the latest build directly:

```
https://github.com/perxel/wp-ai-translate/releases/latest/download/perxel-ai-translate.zip
```

Upload it under **Plugins → Add New → Upload Plugin**, activate, then open
**Tools → AI Translate → Settings** and pick a provider and add its API key.

## WP-CLI

```
wp perxel-ai-translate run --lang=en --post_type=page,post --dry-run   # estimate only
wp perxel-ai-translate run --lang=en --post_type=page --max-cost=3 --batch=5
wp perxel-ai-translate run --run=7        # continue an interrupted run
wp perxel-ai-translate terms --lang=en --dry-run   # translate whole taxonomies (terms of a run are done with it)
wp perxel-ai-translate links --lang=en   # point internal links in translated content at the translated pages
wp perxel-ai-translate runs               # latest runs with their cost
wp perxel-ai-translate tick               # move background runs along now
wp perxel-ai-translate config             # show / set provider, key, model, notes
```

Posts that already have a translation are skipped, so repeating a command
resumes where it stopped.

## External services

The plugin sends the text of the posts you choose to translate to the AI
provider you pick in Settings, only when you start a translation or press *Test*.

- **OpenRouter** (default): [Terms](https://openrouter.ai/terms),
  [Privacy](https://openrouter.ai/privacy).
- **Anthropic** (Messages API, `api.anthropic.com`): your key goes in the
  `x-api-key` header. [Commercial Terms](https://www.anthropic.com/legal/commercial-terms),
  [Privacy Policy](https://www.anthropic.com/legal/privacy).

## License

GPL-2.0-or-later. See [LICENSE](LICENSE). Issues and pull requests welcome.
