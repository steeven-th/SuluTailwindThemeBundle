<div align="center">
    <img width="150" src="./doc/images/logo.png" alt="Itech World logo">
</div>

<h1 align="center">Tailwind Theme Bundle</h1>
<h3 align="center">Complete theming system for <a href="https://sulu.io" target="_blank">Sulu CMS 3.x</a></h3>

<p align="center">
    <a href="LICENSE" target="_blank">
        <img src="https://img.shields.io/badge/license-MIT-green" alt="GitHub license">
    </a>
    <a href="https://sulu.io/" target="_blank">
        <img src="https://img.shields.io/badge/sulu-%3E=3.0-cyan" alt="Sulu compatibility">
    </a>
</p>

<p align="center">
    A design-token-based theming system that compiles JSON configuration into CSS custom properties.<br>
    Manage colors, typography, buttons, site-wide defaults, block variants, and menu styles from the Sulu admin interface.
</p>

<p align="center">
    <a href="doc/screenshots.md"><strong>See screenshots of the admin interface</strong></a>
</p>

---

## Requirements

* PHP >= 8.2
* Sulu CMS >= 3.0
* Doctrine ORM >= 3.0
* Tailwind CSS >= 4.0 (configured with PostCSS)
* Webpack Encore

> **Important:** Tailwind CSS must be installed and configured with PostCSS in your Webpack Encore project **before** installing this bundle. Follow the official [Tailwind CSS Symfony guide](https://tailwindcss.com/docs/installation/framework-guides/symfony) if you haven't set it up yet. This includes installing `@tailwindcss/postcss`, creating a `postcss.config.js`, and enabling `.enablePostCssLoader()` in your `webpack.config.js`.

## Features

* **Design tokens**: Store all theme settings as structured JSON, compiled to CSS custom properties
* **Admin interface**: Full CRUD with 7 tabs (details, colors, typography, buttons, defaults, block variants, menu)
* **Multi-webspace support**: Assign different themes to different webspaces (sites) in a multi-site Sulu installation
* **Multiple themes**: Create and switch between 7 preset themes (corporate, creative, minimal, nature, halloween, christmas, megamenu)
* **Named palette**: 10 base color roles + unlimited brand colors, each named by slug and expanded to OKLCH shades under a stable `--color-<role>` alias and a `--color-<slug>` alias
* **CSS compilation**: Automatic generation of `:root` variables, `.iw-variant--<slug>` classes, `.iw-button--<slug>` styles
* **Shared CSS**: Multiple webspaces using the same theme share a single compiled CSS file
* **Google Fonts, served by the site**: the fonts picked in the typography settings are downloaded once and served from your own domain, so no visitor IP address reaches Google (falls back to the Google stylesheet when the files cannot be fetched)
* **Block variants**: Slug-named per-block color schemes applied via CSS custom properties. Each block keeps four switches over what its variant actually paints - block background, block border, content background, content border - so one block can drop the outline or the fill without a variant of its own
* **Menu configuration**: Configurable menu type, colors, animation, and display options, plus the bar chrome — bottom rule, drop shadow, background opacity and backdrop blur — and a transparent-mode logo variant that cross-fades with the background on scroll
* **Footer configuration**: Ready-made footer layouts (columns/centered/minimal) with colors of their own, like the menu
* **Twig integration**: Helper functions for including theme CSS, fonts, block styles, and menu config
* **Article blocks**: 3 article-specific blocks for pages — article list (grid/list/cards), article carousel, article featured (hero/side-by-side/spotlight)
* **Accordion / FAQ block**: built on native `<details>`/`<summary>` — keyboard operation, the expanded state announced to screen readers and "one item open at a time" all work **without JavaScript**. Optional schema.org `FAQPage` markup and deep links to a single answer
* **External embeds**: an iframe block with server-side URL validation (https only, no credentials, optional host allowlist), a sandbox that never lets an embed redirect your page, and per-block camera/microphone/geolocation opt-in
* **Third-party consent**: consent-gated embeds carry **no `src` at all** until allowed: no request, no cookie, no IP disclosed. Driven by a neutral `window.iwConsent` API that plugs into any cookie manager in three lines (adapters documented for Axeptio, Tarteaucitron, Klaro, Cookiebot, Didomi). Each placeholder names the company receiving the data and links its privacy policy, from a third-party services inventory editors complete per locale
* **Code / widget block**: paste a third-party widget; it runs sandboxed by default, with the theme stylesheet injected and self-sizing so it looks and behaves native. Unsandboxed execution is a project-level opt-in, never an editor decision
* **Server-side article filtering**: the article listing page filters, sorts and paginates articles from the URL query string (`?category=&tag=&q=&sort=&page=`) — SEO-friendly, shareable URLs, works without JavaScript. A left filter sidebar (search, sort, category/tag checkboxes) lets visitors refine the list within the editorial scope defined by the admin in the smart_content.
* **Site-wide cards**: configure surface, title/text/badge colors, title and text sizes, border (width + style), padding, image ratio and composable hover effects (card transform, image effect, shadow, border color, duration, easing) from the admin **Components → Cards** section (applies to every card)
* **Adaptive component surfaces**: transverse components (filter sidebar, pagination, breadcrumb, badges, cards) derive their neutral colors from semantic `--color-surface*` tokens that adapt to light/dark themes automatically, and are overridable globally or per-component in **Components → Surfaces**
* **Image credits and AI label**: the credits of the media library show on every image, in a corner of the box it is rendered in (crop included), and an image declared as made or modified with AI in the media form carries the European Union "AI" icon with a translated label, as the AI Act (article 50) asks. See **[Credits and AI label](doc/css-api/images.md#credits-and-ai-label)**
* **Interactive maps (Leaflet)**: every Sulu `location` field (location block, CTA accessory, form widget) renders an interactive Leaflet map with cooperative scroll-zoom (Ctrl + wheel, two-finger touch), a themed SVG marker (or a custom image from the media library), a POI popup (title, address, "open in maps" link) and configurable tile providers (OpenStreetMap, Carto, or custom URL) from **Components → Maps**
* **Error page**: 404, 410, 403 and 500 in the site's layout and the theme's colors, with a way back home and the site search on a missing or removed page, wired with one line in the webspace. No exception detail ever reaches the page
* **Theme export / import**: move a configured theme between installations as a JSON file - pull the production design into a local install, commit the theme next to the code, or reuse a palette on the next project. Buttons in the admin, `iw-sulu:theme:export` / `iw-sulu:theme:import` on the console
* **CLI commands**: Install preset themes, assign to webspaces, recompile CSS, export/import a theme, and run integration diagnostics from the command line
* **Auto-recompile**: Doctrine listener recompiles CSS on theme save

## Installation

### 1. Require the bundle

```bash
composer require itech-world/sulu-tailwind-theme-bundle
```

For local development with a path repository, add to your project's `composer.json`:

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "../SuluTailwindThemeBundle"
        }
    ],
    "require": {
        "itech-world/sulu-tailwind-theme-bundle": "dev-dev"
    }
}
```

### 2. Register the bundle

If Symfony Flex doesn't register it automatically, add to `config/bundles.php`:

```php
return [
    // ...
    ItechWorld\SuluTailwindThemeBundle\ItechWorldSuluTailwindThemeBundle::class => ['all' => true],
];
```

### 3. Register routes

Add the following to your `config/routes.yaml`:

```yaml
itech_world_sulu_tailwind_theme:
    resource: '@ItechWorldSuluTailwindThemeBundle/src/Controller/'
    type: attribute
```

### 4. Register frontend assets

The bundle provides Stimulus controllers and CSS that need to be compiled by Webpack Encore.

**Add the npm package** to your project's `package.json`:

```json
{
    "devDependencies": {
        "@itech-world/sulu-tailwind-theme-bundle": "file:vendor/itech-world/sulu-tailwind-theme-bundle/assets"
    }
}
```

**Import the CSS** and add the bundle's templates as a Tailwind source in your `assets/styles/app.css`:

```css
@import "tailwindcss";
@import "@itech-world/sulu-tailwind-theme-bundle";
@import "@itech-world/sulu-tailwind-theme-bundle/styles/tailwind-theme-bridge.css";
@source "../../vendor/itech-world/sulu-tailwind-theme-bundle/templates";
```

> `@import "tailwindcss"` **must come first** — it activates the Tailwind compiler. Without it, your CSS is processed as plain CSS and no utility class will work.
>
> The **theme bridge** registers all CSS custom properties (colors, typography, borders, buttons, menu) as Tailwind 4 `@theme` tokens. This enables utility classes like `bg-primary`, `text-error-500`, `font-heading`, `rounded-image`, etc. Without it, you would need to use the verbose `bg-[var(--color-primary)]` syntax.
>
> The `@source` directive tells Tailwind CSS 4 to scan the bundle's Twig templates for utility classes. Without it, classes used in menu and block templates won't be compiled.

**Register the Stimulus controllers** in your `assets/controllers.json`:

```json
{
    "controllers": {
        "@itech-world/sulu-tailwind-theme-bundle": {
            "lightbox": {
                "enabled": true,
                "fetch": "lazy"
            },
            "menu": {
                "enabled": true,
                "fetch": "lazy"
            },
            "slider": {
                "enabled": true,
                "fetch": "lazy"
            },
            "hero_parallax": {
                "enabled": true,
                "fetch": "lazy"
            },
            "carousel3d": {
                "enabled": true,
                "fetch": "lazy"
            },
            "key_figures": {
                "enabled": true,
                "fetch": "lazy"
            },
            "location_overlay": {
                "enabled": true,
                "fetch": "lazy"
            },
            "location_map": {
                "enabled": true,
                "fetch": "lazy"
            },
            "combobox": {
                "enabled": true,
                "fetch": "lazy"
            },
            "fileinput": {
                "enabled": true,
                "fetch": "lazy"
            },
            "article_filters": {
                "enabled": true,
                "fetch": "lazy"
            },
            "back_to_top": {
                "enabled": true,
                "fetch": "lazy"
            },
            "share": {
                "enabled": true,
                "fetch": "lazy"
            },
            "reading_progress": {
                "enabled": true,
                "fetch": "lazy"
            },
            "toc": {
                "enabled": true,
                "fetch": "lazy"
            },
            "accordion": {
                "enabled": true,
                "fetch": "lazy"
            },
            "consent": {
                "enabled": true,
                "fetch": "eager"
            },
            "embed_resize": {
                "enabled": true,
                "fetch": "lazy"
            }
        }
    },
    "entrypoints": []
}
```

> ⚠️ The `consent` controller is the one entry that must **not** be `lazy` like the others. It installs the `window.iwConsent` API your cookie manager calls, so it has to exist before any embed decides whether it may load — with `lazy` it is fetched asynchronously and an early manager callback hits an undefined API, which fails intermittently (fine on a warm cache, broken on a cold one). It also prevents a placeholder flash on already-granted embeds. It is required as soon as one embed waits for consent, which YouTube and Vimeo videos always do, unless the site is set to `consent.mode: none`. A video with a poster image needs it whatever the mode: the image stays in front of the player until the visitor clicks play. See **[Consent](doc/consent.md)** for the full rationale and the ready-made adapters.

> The `accordion` controller is **optional**. The accordion block is built on native `<details>`/`<summary>` and is fully functional without JavaScript — including "one item open at a time". The controller only backfills that grouping on browsers predating Chrome 120 / Safari 17.2 / Firefox 130, and opens the panel targeted by the URL fragment.

**Configure Webpack** to disable symlink resolution in your `webpack.config.js`:

```js
// Replace the last line:
// module.exports = Encore.getWebpackConfig();

// With:
const config = Encore.getWebpackConfig();
config.resolve.symlinks = false;
module.exports = config;
```

> This is required so that Webpack treats the bundle's Stimulus controllers as `node_modules` files (skipping Babel transpilation) and resolves their dependencies correctly.

Then install and rebuild your assets:

```bash
npm install
npm run build
```

### 5. Register admin assets

Edit the `assets/admin/package.json` to add the bundle to the list of bundles:
```json
{
    "dependencies": {
        // ...
        "sulu-itech-world-sulu-tailwind-theme-bundle": "file:../../vendor/itech-world/sulu-tailwind-theme-bundle/public/js"
    }
}
```

Edit the `assets/admin/app.js` to add the bundle in imports:
```js
import 'sulu-itech-world-sulu-tailwind-theme-bundle';
```

In the `assets/admin/` folder, run the following command:
```bash
npm install
npm run build
```

or

```bash
yarn install
yarn build
```

### 6. Update the database schema

```bash
php bin/adminconsole doctrine:schema:update --force
```

### 7. Install a preset theme (optional)

```bash
# Install a single preset theme
php bin/adminconsole iw-sulu:theme:install corporate

# Install and assign to a specific webspace
php bin/adminconsole iw-sulu:theme:install corporate --webspace=website

# Install all available preset themes at once
php bin/adminconsole iw-sulu:theme:install --all
```

Available presets: `corporate`, `creative`, `minimal`, `nature`, `halloween`, `christmas`, `megamenu`.

Themes are created in the catalog. To assign them to webspaces, use the `--webspace` option or assign them via the admin UI (see Multi-site setup below).

### 8. Clear the cache

```bash
php bin/adminconsole cache:clear
```

## Configuration

The bundle works with **zero configuration**. The only optional setting is the Google Fonts API key for the Font Picker autocomplete.

### Google Fonts API key (optional)

The typography tab includes a **Font Picker** with autocomplete for Google Fonts. To enable it:

1. **Get an API key** from the [Google Cloud Console](https://console.cloud.google.com/apis/credentials):
   - Create a project (or use an existing one)
   - Enable the **Google Fonts Developer API** in [API Library](https://console.cloud.google.com/apis/library/webfonts.googleapis.com)
   - Create an API key in **Credentials**
   - (Recommended) Restrict the key to the **Google Fonts Developer API** only

2. **Add the key to your `.env` file**:

   ```env
   GOOGLE_FONTS_API_KEY=your_api_key_here
   ```

3. **Configure the bundle** in `config/packages/itech_world_sulu_tailwind_theme.yaml`:

   ```yaml
   itech_world_sulu_tailwind_theme:
       google_fonts_api_key: '%env(GOOGLE_FONTS_API_KEY)%'
   ```

4. **Sync the font catalog** (first time or to update):

   ```bash
   php bin/adminconsole iw-sulu:theme:sync-fonts
   ```

   You can also sync from the admin UI by clicking the **sync button (↻)** in the Font Picker.

> **Without an API key**, the Font Picker still works: the Google tab falls back to a free-text input, and the System tab lists 15 cross-platform fonts (Arial, Georgia, Courier New, etc.).

### Google fonts served by the site

Loading a stylesheet from `fonts.googleapis.com` sends the IP address of every visitor to Google, before any consent, and a font cannot wait for consent without breaking the page. German courts have fined sites for it since 2022. The bundle therefore downloads the Google fonts of each theme (CSS and `woff2` files) and serves them from your domain, under `/iw-theme/fonts/`, with a year-long immutable cache. Both the `<link>` of `iw_sulu_tailwind_theme_fonts_link()` and the `@import` of the compiled theme CSS point at that copy. Nothing to configure.

- Compiling a theme (`iw-sulu:theme:compile`, or saving it in the admin) downloads its set, and so does the first page needing one. Run the command at deploy time to spare that first visitor the wait, and to learn right away if the server cannot reach Google:

  ```bash
  php bin/console iw-sulu:theme:fonts-download
  ```

- The files live next to the compiled theme CSS, in `var/cache/iw_sulu_tailwind_theme/fonts/`, outside the Symfony cache: `cache:clear` keeps them. A theme changing its fonts gets a new set.
- When the files cannot be fetched (no network from the server, read-only disk), the page keeps the Google stylesheet, a warning is logged, and the download is not retried for an hour. A theme compiled during such a failure keeps its `@import` from Google until it is compiled again.
- To keep loading the fonts from Google:

  ```yaml
  itech_world_sulu_tailwind_theme:
      fonts:
          self_host: false
  ```

### AI label on images (on by default)

An image whose **Image origin**, in the media form, is *Modified with AI* or *Generated by AI* carries the European Union "AI" icon and a translated label wherever it shows, as the AI Act (article 50) asks of a site publishing realistic AI images. Nothing to configure. Create the table holding the origins with `doctrine:schema:update` (see [Credits and AI label](doc/css-api/images.md#credits-and-ai-label)). Switch it off only when the site labels such images another way:

```yaml
itech_world_sulu_tailwind_theme:
    media:
        ai_label: false
```

### Restricting what the iframe block may embed (optional)

The iframe block only ever embeds `https` URLs, rejects credentials in the URL, and never grants the embed permission to navigate the hosting page. That is enough for most sites, since the URL is typed by an authenticated editor.

If you want to go further and pin the providers your editors may embed, declare a host allowlist:

```yaml
itech_world_sulu_tailwind_theme:
    blocks:
        iframe:
            allowed_hosts: ['www.youtube.com', 'calendly.com']
```

An entry also covers its subdomains (`example.com` matches `widget.example.com`), matching whole labels only — `evil-example.com` does **not** match `example.com`. A URL outside the list simply renders nothing. Leave the list empty (the default) to allow any `https` host.

On a multi-site project each site can pin its own providers — see [Per-site settings](#per-site-settings-multi-site-projects).

### Site identity for search engines (optional)

Create a snippet with the **Site identity** template and assign it to the **Site identity (search engines)** area of a site: its home page then tells search engines who the site belongs to (company, local business, professional service or person), where it works and when it is open, which local searches need. Each site has its own. To offer a more precise LocalBusiness subtype:

```yaml
itech_world_sulu_tailwind_theme:
    site_identity:
        extra_types: [Restaurant, Dentist]
```

See [Site identity](doc/structured-data.md#site-identity).

### Declaring the button styles your CSS depends on (optional)

Project CSS that decorates a button style targets its slug (`.iw-button--profile-employer`), which editors can rename in the admin. List those slugs and a theme lacking one is reported by `iw-sulu:theme:compile`, the log, `iw:tailwind-theme:check` and a warning in the Buttons tab of the theme while it is being edited, instead of the rule silently matching nothing:

```yaml
itech_world_sulu_tailwind_theme:
    required_button_styles: [profile-employer, profile-employee]
```

See [Project-specific ornaments](doc/css-api/buttons.md#project-specific-ornaments).

### Code block: allowing unsandboxed execution (optional, off by default)

The code block lets editors paste a third-party widget. By default that markup always runs inside a sandboxed iframe: it can execute its own scripts, but cannot reach the page's DOM, cookies, or your admin session.

Some widgets genuinely need the page — chat bubbles, analytics tags, anything positioned over the whole site. For those, a project can expose a per-block escape hatch:

```yaml
itech_world_sulu_tailwind_theme:
    blocks:
        code:
            allow_unsandboxed: true
```

This does not disable the sandbox; it makes a *Run without isolation* checkbox appear in the block form. Until then the checkbox does not exist at all.

> ⚠️ **Understand what this grants.** Sulu has no per-block permission: anyone who can edit a page can use the block. With this enabled, an editor can execute arbitrary JavaScript on the public site — and, because Sulu's preview renders pages in a same-origin iframe, in the browser of any administrator who previews that page. In effect, every page editor becomes an administrator of the site. Read **[Code block security](doc/code-block-security.md)** before turning it on.
>
> Turning it back to `false` is an immediate, safe rollback: a stored `unsandboxed` value is ignored without the opt-in, so every existing block returns to the sandbox with no migration.

> This one setting stays **project-wide** and cannot be set per site. Block templates are registered once for the whole admin, so opening it for one site would ship the checkbox to every site's forms — and a checkbox that does nothing on the page you are editing is worse than no checkbox. If a single site of the project must not have it, leave it off everywhere.

### Per-site settings (multi-site projects)

Bundle configuration is resolved once for the whole project, which is right for most settings and wrong for a few: the providers one site embeds have nothing to do with its neighbour's, and two sites with different style guides do not open the same editorial freedoms.

A `webspaces` table overrides settings for one site, keyed by webspace key:

```yaml
itech_world_sulu_tailwind_theme:
    # Project-wide values, used by every site that does not override them
    title_editor:
        blocks:
            highlight: true
            color: true
    blocks:
        iframe:
            allowed_hosts: ['www.youtube.com']

    webspaces:
        client-a:
            blocks:
                iframe:
                    allowed_hosts: ['calendly.com']   # this site embeds Calendly, not YouTube
            title_editor:
                blocks:
                    color: false                      # stricter style guide on this site
```

**A site names only what it changes.** Above, `client-a` keeps `title_editor.blocks.highlight: true` from the project, because it never mentioned it. Anything absent falls through, so adding this table changes nothing for the sites that are not listed, and a single-site project never writes it.

**A list is replaced, not merged.** `client-a` above allows Calendly and *not* YouTube. An allowlist that quietly gained entries from the project would be an allowlist nobody wrote.

What can be overridden:

| Setting | Per site | Why |
|---|---|---|
| `blocks.iframe.allowed_hosts` | yes | Read when the page renders, so each site answers for itself |
| `title_editor.blocks` / `title_editor.pages` | yes | Read by the admin field for the site being edited |
| `turnstile.site_key` / `turnstile.secret_key` | yes | One project, several Cloudflare accounts |
| `consent.mode` | yes | One site may run a cookie manager, its neighbour not. See [Consent](doc/consent.md#choosing-the-mechanism-one-setting-for-the-site) |
| `consent.services` | no | Its keys are the choices of a list in the admin, which has no site to read an override from. See [Consent](doc/consent.md#the-third-party-services-inventory) |
| `events.timezone` | yes | Sites of one project may sit in different zones. See [Events](doc/events.md#timezone) |
| `events.currency` | yes | Sites of one project may sell in different currencies. See [Events](doc/events.md#price-and-registration) |
| `turnstile.enabled` | no | It decides whether the field type is registered in the form builder, once for the whole admin |
| `blocks.code.allow_unsandboxed` | no | See the warning above: it decides which block template the whole admin gets |
| `article_templates` | no | An article is attached to a site in its own settings, long after it was created from a type. Use the per-group security contexts instead |

### Cloudflare Turnstile anti-spam field (optional, off by default)

SuluFormBundle ships no active anti-spam protection: its honeypot defaults to `null` and its reCAPTCHA field only registers when the Google EWZ bundle is installed. This bundle adds an opt-in **Cloudflare Turnstile** field — free, privacy-friendly, and invisible for most visitors.

```yaml
itech_world_sulu_tailwind_theme:
    turnstile:
        enabled: true
        site_key: '%env(TURNSTILE_KEY)%'
        secret_key: '%env(TURNSTILE_SECRET)%'
```

Editors then pick **Cloudflare Turnstile** in the form builder, in the *special* group. Submissions without a valid token are rejected server-side: no mail is sent and nothing is stored. The widget follows the block variant (light or dark) and the form locale on its own.

The widget, the field and the token verification are the bundle's own, so each site of a multi-site project can hold **its own Cloudflare account** — declare its key pair under [Per-site settings](#per-site-settings-multi-site-projects). A site that declares none uses the project pair. Keys stay in environment variables, never in the theme.

Left disabled, nothing changes and the field is simply not offered. Enabled without declaring the keys stops the build rather than shipping a form that refuses every submission.

> See **[Cloudflare Turnstile](doc/turnstile.md)** for the multi-site setup, the Cloudflare test keys, the appearance rules, and how to override the error message.

### Title editor buttons (optional)

Block, page and article titles are edited with a small field that spans several lines and can put a few words forward in another color. Which buttons an editor gets is a project decision:

```yaml
itech_world_sulu_tailwind_theme:
    title_editor:
        blocks:
            highlight: true    # colors the selection with the variant highlight color
            color: false       # lets the editor pick a palette color per word
        pages:
            highlight: false
            color: true
```

Those are the defaults, so leaving this out changes nothing. Values merge key by key: setting only `blocks.color` leaves the rest alone.

Two sites of one project can open different editorial freedoms — see [Per-site settings](#per-site-settings-multi-site-projects). An article form reads the project-wide values, since an article is attached to a site in its own settings rather than at creation.

> See **[Title editor](doc/title-editor.md)** for the stored syntax, the per-field XML override, and the CSS classes behind it.

### Article templates (optional)

The bundle provides ready-to-use article templates (News, Event, Blog Post) that integrate with [SuluArticleBundle](https://github.com/sulu/sulu). They are **opt-in** and disabled by default.

**Requirements:** The Sulu article package must be installed in your project (`sulu/sulu` includes it by default in 3.x).

**Enable the templates** in `config/packages/itech_world_sulu_tailwind_theme.yaml`:

```yaml
itech_world_sulu_tailwind_theme:
    article_templates:
        enabled: true
```

After enabling, clear the admin cache:

```bash
php bin/adminconsole cache:clear
```

Three article templates will appear in the admin, each in its own tab:

| Template | Group | Description |
|----------|-------|-------------|
| **News** (`iw_news`) | news | Press/news articles with hero, authors, dates, categories, tags |
| **Event** (`iw_event`) | events | Events with start/end dates, location (physical or online), organizer |
| **Blog Post** (`iw_blog_post`) | publications | Blog/journal articles with excerpt and reading time |

All templates are assembled from shared [XML fragments](config/templates/fragments/) (`article-header`, `hero-content`, `article-authors`, `page-blocks`, etc.) that you can also include in your own custom article templates via `xi:include`. The full list is in [page templates](doc/page-templates.md#available-fragments).

An article has the **same head as a page**, from the shared `hero-content.xml` fragment: a main image, a **displayed title** that replaces the H1 (with words put forward and coloured, as on a page) and a subtitle. The `<title>` tag, Open Graph, the structured data, listings and cards keep the article title.

The article body accepts the **same 17 block types as a page**, because both include the same `page-blocks.xml` fragment. The full list is in [Available block types](doc/page-templates.md#available-block-types). Blocks render through the shared dispatcher, so one behaves identically in an article and on a page.

Each article type comes with **multiple page styles** that can be selected via theme configuration:

| Type | Available styles | Default |
|------|-----------------|---------|
| **News** | `classic`, `magazine`, `minimal` | `classic` |
| **Event** | `card_info`, `timeline` | `card_info` |
| **Blog Post** | `classic`, `editorial`, `sidebar` | `classic` |
| **Listing** | `grid`, `list`, `cards` | `grid` |

Article templates extend the project's `base.html.twig` — your menu, footer, and layout are automatically inherited.

> You can restrict which templates are loaded using the `types` whitelist:
> ```yaml
> itech_world_sulu_tailwind_theme:
>     article_templates:
>         enabled: true
>         types: ['news', 'event']  # blog_post is not registered at all
> ```
>
> A type left out brings nothing with it: no template, no list tab in the admin, and no security context of its own. Naming a type the bundle does not ship (`news`, `event`, `blog_post`) stops the build rather than registering nothing silently.
>
> To open a type to some editors only, keep it registered and use its security context: Sulu creates one per article group, so a role can be granted `news` alone. That is also the answer on a multi-site project, where an article chooses its site after it was created from a type.

#### Article listing page (server-side filtering)

The `iw_article_listing` page template renders a filtered, paginated article list. Create a page with this template (e.g. `/news`, `/blog`) and the articles are filtered **server-side** from the URL query string:

> A listing page carries the same **Hero** section as a regular page — banner image, `heroTitle` overriding the H1, subtitle — and the same site-wide appearance from **Components → Page hero**. Article pages take their banner height from that setting too, so pages, listings and articles share one banner style instead of three.

| Query param | Example | Description |
|-------------|---------|-------------|
| `category` | `?category=news` | Filter by category key (slug). Multiple values comma-separated (`news,blog`), OR-combined. |
| `tag` | `?tag=featured` | Filter by tag name. Multiple values comma-separated, OR-combined. |
| `q` | `?q=release` | Full-text search on title and content (uses the Sulu search index). |
| `sort` | `?sort=title` | Sort order: `recent` (default, newest first), `oldest`, `title` (A→Z). |
| `page` | `?page=2` | Page number (12 articles per page). |

Filters combine (`/news?category=news&q=release&sort=title&page=2`) and pagination links preserve the active filters. URLs are shareable and SEO-friendly; filtering works without JavaScript.

**What the page lists.** The page asks whether it lists *articles*, *upcoming events* or *past events*, and shows the selection that answers it — each one bound to the provider that can answer it, so the preview in the admin lists what the site will list. On an agenda the articles are ordered by the date an editor typed into the event, an event stays listed until it is over, and the sort dropdown disappears since the order is the calendar's. See **[Events and agendas](doc/events.md)**.

**Style and image ratio per page.** The **Display** section of the page may depart from the theme for this listing alone: its **listing style** (grid, list, cards) and its **card image ratio**, A4 posters on the news and a list of publications next to it. Left on *Theme setting*, the page follows the theme. A ratio picked here applies to the `list` style too, with a narrower thumbnail when it is portrait. Projects add their own ratios with an `iw_ratio_*` image format, see [Ratios an editor can pick](doc/css-api/images.md#ratios-an-editor-can-pick).

**Editorial scope vs visitor filters.** The page's smart_content defines the **editorial scope** — the admin picks the article types (news/event/blog), optional base categories/tags, default sort and a result cap. The visitor filters **refine within that scope**: the chosen type is always enforced, and the sidebar/URL filters narrow the list further (a search for "blog" on a News page returns nothing — it never escapes the news scope). The visitor sort overrides the admin default.

**Filter sidebar.** A left sidebar exposes a search box, a sort dropdown (most recent / oldest / title) and category/tag checkboxes. The checkboxes are **contextual**: only the categories and tags actually used by the articles in the page's editorial scope are listed (a category with no article on this page is not shown), so visitors never land on an empty filter. The list reflects the scope, not the visitor's active selection, so options stay stable while filtering. It is a plain GET form — filtering works without JavaScript. Restyle it with the `--iw-article-filters-*` and `--iw-article-layout-*` custom properties; no Twig override needed.

**Layout & enabled controls.** Under **Articles > Filter sidebar & table of contents** you can pick the **sidebar layout** — *left column* (default), *right column*, *top bar* (a full-width horizontal bar above the results, controls flowing in a wrapping row), or *drawer* (a permanent offcanvas behind a **Filters** button at every screen size) — and toggle each control on/off (*search*, *sort*, *categories*, *tags*; all on by default). Left/right/top-bar collapse into the drawer on small screens; the drawer style is offcanvas everywhere. Tune the top bar via the `--iw-article-filters-topbar-*` custom properties.

**Mobile drawer.** On small screens (< 768px) the left/right sidebar collapses behind a **Filters** button and slides in as an offcanvas drawer. A click on the backdrop, the close button, `Escape` or "Apply" closes it. The button carries a badge with the active-filter count. This is progressive enhancement: with JavaScript disabled the sidebar simply stays stacked above the results and keeps working. Tune the drawer with the `--iw-article-filters-drawer-*` (panel width, background, shadow, transition, z-index), `--iw-article-filters-toggle-*` (the Filters button + count badge) and `--iw-article-filters-backdrop-*` (overlay) custom properties. The motion is disabled automatically under `prefers-reduced-motion`.

The **Filters** button has its own button-style picker under **Articles > Filter sidebar & table of contents** (separate from the "Apply" button, since it sits on the page background): leave it empty for the neutral surface style, or pick a theme button variant (primary / secondary / accent) — the count badge stays legible whichever you choose.

**Floating Filters button.** **Floating "Filters" button (mobile)**, in the same group, takes the button out of the page on phones (< 768px) and pins it against the left or right edge of the screen, so it follows the scroll. It shows a funnel icon in place of its label, which stays for screen readers, and the active-filter count rides its corner. **Position of the floating button** places it along that edge: *top* stays under the sticky menu bar (`--iw-menu-bar-height`), *middle*, or *bottom* (the default), which rises with the footer once it comes into view so it never covers its links, and stands above the back-to-top button on the right. The controller finds the footer with `.iw-footer, body > footer, [role="contentinfo"]`, a project footer of its own can be named with `data-article-filters-footer-value` on the layout. Tune it with `--iw-article-filters-floating-gap` (space to the menu bar, the screen bottom or the footer, default `1rem`), `-z` (`45`, under the drawer backdrop), `-padding`, `-shadow` and `-icon-size`. The drawer style keeps its button in the page from 768px.

**AJAX filtering.** With JavaScript on, filtering happens over AJAX: the form submit, the in-page filter links (pagination, active-filter chips, "clear all") and — when auto-submit is enabled — the sidebar changes fetch the filtered URL, swap only the results region and update the address bar (`history.pushState`), with no full page reload. Browser back/forward re-fetch the results and re-sync the sidebar. The results dim while loading (override `--iw-article-layout-loading-*`). This is progressive enhancement: with JavaScript disabled the plain GET form reloads the page as usual, and any fetch failure falls back to a normal navigation.

**Auto-submit (optional).** Enable **Auto-submit filters** under **Articles > Filter sidebar & table of contents** to filter as soon as the visitor ticks a category/tag or changes the sort (the search field filters after a short debounce), hiding the redundant "Apply" button. With it off (the default), the visitor batches their choices and clicks "Apply" — either way the request goes over AJAX. With JavaScript disabled the "Apply" button stays and the form behaves normally.

> **Full-text search requires a search index.** The `q` parameter queries Sulu's website search index. After installing the bundle (or importing existing articles) run an initial reindex so articles become searchable:
>
> ```bash
> php bin/console cmsig:seal:reindex
> ```
>
> The index then stays up to date automatically as articles are published/unpublished. Category and tag filtering work without reindexing (they query the database directly).
>
> _Multi-webspace:_ a listing shows the articles of the site it is displayed on — the ones whose **main webspace** is that site, plus those listing it among their **additional webspaces** (article **Settings > Webspace**). Nothing to configure: the page takes the site it is served from.

#### Site-wide components

Optional floating helpers shown across the whole site, enabled under **Components > Site-wide components** (off by default). They are progressive enhancement — nothing shows without JavaScript.

- **Back to top** — a floating button that fades in once the visitor scrolls past a configurable threshold (px) and smoothly scrolls back up. Its **shape** (round → square), **size** (S/M/L), **background** and **icon colors**, and **icon** are all configurable in the admin. The icon is a preset (arrow / chevron / double chevron / thin arrow) or a **custom image from the media library** (SVG recommended) which overrides the preset. Fine-tune further via the `--iw-back-to-top-*` custom properties (offset, shadow, hover). It honors `prefers-reduced-motion`.

The bundle's `base.html.twig` renders it automatically when enabled. **If you use your own base template** (the bundle's `base.html.twig` is only an example), copy the include into it, before the closing `</body>`:

```twig
{% if iw_sulu_tailwind_theme.components_backToTopEnabled|default(false) %}
    {% include '@ItechWorldSuluTailwindTheme/components/_back_to_top.html.twig' with {
        threshold: iw_sulu_tailwind_theme.components_backToTopThreshold|default(400),
    } only %}
{% endif %}
```

#### Reading components (article pages)

Optional helpers rendered on article pages by the bundle's article layout, enabled under **Articles > Reading components** (off by default).

- **Share buttons** — a row of share actions for the current article: **native share** (the device's share sheet via the Web Share API — when the API is unavailable it falls back to copying the link), **copy link** (with a "Link copied!" confirmation) and **email** (a `mailto:` link with the article title and URL pre-filled). Each button can be toggled individually, and the row's **position** is configurable: below the header, at the end of the article, or both. Each article style places the header row where it belongs in its layout (e.g. the news *magazine* style renders it inside the inline hero content, *minimal* inside its centered header) — custom styles can do the same by overriding the `article_share_header` block to empty and including `components/_article_share.html.twig` where the row should sit. The buttons have their own **button-style picker** in the admin: leave it empty for the neutral surface style (derived from the semantic surface tokens, so it adapts to light/dark themes), or pick a theme button variant (primary / secondary / accent). Fine-tune further via the `--iw-share-*` custom properties (gap, padding, border, hover). This is progressive enhancement: without JavaScript the email link still works, and the JS-powered buttons stay hidden.

The share row is a reusable partial — include it in your own templates to share any URL:

```twig
{% include '@ItechWorldSuluTailwindTheme/components/_share.html.twig' with {
    url: 'https://example.org/some-page',
    title: 'Some page',
} only %}
```

- **Table of contents** — a collapsible "Table of contents" panel built automatically from the article's `h2`/`h3` headings: anchors are generated (slugified, deduplicated), the entry of the section being read is highlighted (scroll-spy), and anchor clicks scroll smoothly (honoring `prefers-reduced-motion`) while keeping the URL shareable. The **position** is configurable — top of the article, or **floating**: pinned on the right from the `xl` breakpoint up, and below that the panel slides off-canvas behind a floating edge button (closing on Escape or after navigating; on column layouts like the blog *sidebar* style the floating mode renders inside the sticky side column instead) — as well as the **depth** (main headings only, or with subheadings indented). Headings inside `<aside>` elements are ignored, and the panel stays hidden when fewer than two headings are found. Restyle it via the `--iw-toc-*` custom properties. The partial is reusable: include `components/_toc.html.twig` with a `selector` parameter to index any content element.

- **Reading progress bar** — a thin bar fixed at the top of the viewport that fills as the visitor scrolls through the article content. Its **thickness** (thin / medium / thick) and **color** are configurable in the admin; an empty color derives from the surface accent token, so it adapts to the theme. Fine-tune further via the `--iw-reading-progress-*` custom properties (z-index, track background, transition). Progressive enhancement: nothing shows without JavaScript, and the fill transition honors `prefers-reduced-motion`. The partial is reusable too — include `components/_reading_progress.html.twig` with a `selector` parameter to track any content element.

## Usage

### Admin interface

Navigate to **Settings > Themes** in the Sulu admin panel. From there you can:

1. **Create a theme**: Click "Add", fill in the name and label
2. **Configure the palette**: Rename the 10 base color roles (primary, secondary, accent, background, black, white, neutral, error, warning, success) and add unlimited brand colors — each named by a unique slug and expanded to 11 OKLCH shades. Text/link/link-hover colors are set alongside, and named gradients under Colors > Gradients (see [Gradients](doc/gradients.md)).
3. **Configure typography**: Select fonts for headings/body/accent via the Font Picker (Google Fonts autocomplete, system fonts, or free text)
4. **Configure buttons**: Define unlimited button styles (named by slug) plus shared padding — colors, hover states, radius, border width/style, and five composable hover effects (shadow, transform, opacity, duration, easing). See [Button hover effects](doc/button-effects.md) for the full catalog.
5. **Configure defaults**: Set the three radius values (cards, images, paragraphs) - blocks follow them by default and can override each one individually - and the shape of the cards drawn outside blocks (article listings, related rows, search results) under **Cards outside blocks**
6. **Configure blocks**: Everything a block reads from the theme sits under the **Blocks** tab, and no block reads anything else:
   - **Variants**: named color schemes (slug-based), each referencing a button style by slug. The colours of a block and of its cards
   - **Defaults**: the padding of blocks and of their surfaces, four block spacings (between the two content zones of split blocks, between a block's titles and its content, inside image grids, inside the other component grids) and the maximum width of a block's content - a modal picks which blocks and which styles it applies to, and each block can still override it
   - **Cards**: the shape of every card a block draws - text sizes, padding (each block's own, none on the cards a variant does not paint, or one value for all), image ratio, margin around the image (automatic, as the padding, none or a length), hover and shadow. A button copies the settings of the cards outside blocks, and the Cards outside blocks tab has one copying the other way
7. **Configure menu**: Choose menu type, colors, animation, and display options

### Multi-site setup

In a multi-webspace Sulu installation, you can assign different themes to different webspaces:

1. Navigate to **Webspaces** in the Sulu admin
2. Select a webspace and go to the **"Theme"** tab
3. Choose a theme from the dropdown and save

The same theme can be shared across multiple webspaces — they will share the same compiled CSS file. Each webspace can also have its own unique theme.

The theme list in **Settings > Themes** shows a "Webspaces" column indicating which webspaces use each theme.

An article is not scoped to a webspace the way a page is: it declares a main one and may be published on others, each possibly running a different theme. Its content form then offers a switch to set the colour variant and the button style **per site**, while text and layout stay shared. See [Articles on several sites](doc/multi-site-articles.md).

### Page templates

The bundle ships with a ready-to-use page template (`iw_theme_default`) that includes **17 block types**: `text`, `text_images`, `gallery`, `key_figures`, `timeline`, `linked_pages`, `location`, `form`, `document`, `testimonial`, `accordion`, `iframe`, `code`, `separator`, `article_list`, `article_carousel`, and `article_featured`. Call-to-action buttons are not a block of their own: every block above except `form` and `separator` carries its own list of buttons.

To use it, simply select **"Page par défaut"** (or **"Default page"**) as the template when creating a page in the Sulu admin.

The default template also exposes an optional **Hero** section per page — a full-width banner image (`heroImage`, focus-aware), a `heroTitle` that, when set, overrides the page title as the H1 (keep a short page name for menus and a longer editorial headline on the page), and a `heroSubtitle`. Both accept several lines and let an editor put a few words forward in a palette color - see **[Title editor](doc/title-editor.md)**. Its **appearance** (height, parallax, title/breadcrumb placement, positioning, readability veil) is configured **site-wide** in the theme admin under **Components → Page hero**, so every page shares one consistent banner style. See **[Page Templates → Page hero](doc/page-templates.md#page-hero-optional-banner)**.

The template system uses a **modular architecture** with global block types registered via `sulu_admin.templates.block.directories`. You can create your own page templates referencing any subset of blocks, use XInclude fragments to reuse shared properties, and exclude the default template from specific webspaces.

> See **[Page Templates](doc/page-templates.md)** for the full reference: modular architecture, creating custom templates, available block types, XInclude fragments, and excluding templates.

#### Integrating the theme in your base template

Add the theme functions to your `templates/base.html.twig`:

```twig
<head>
    {# Google Fonts #}
    {{ iw_sulu_tailwind_theme_fonts_link()|raw }}

    {# Compiled CSS custom properties #}
    {% set themeCssPath = iw_sulu_tailwind_theme_css_path() %}
    {% if themeCssPath is not empty %}
        <link rel="stylesheet" href="{{ themeCssPath }}">
    {% endif %}

    {# SEO: Open Graph + Twitter Cards (renders meta tags for social sharing) #}
    {% include '@ItechWorldSuluTailwindTheme/seo/_opengraph.html.twig' ignore missing %}
    {% include '@ItechWorldSuluTailwindTheme/seo/_twitter_card.html.twig' ignore missing %}

    {# SEO: JSON-LD structured data — leave empty, article templates fill it automatically #}
    {% block seo_structured_data %}{% endblock %}

    {{ encore_entry_link_tags('app') }}
</head>
<body class="bg-[var(--color-background)] text-[var(--color-text)]">
    {# Dynamic menu #}
    {% set menuConfig = iw_sulu_tailwind_theme_menu_config() %}
    {% if menuConfig is not empty and menuConfig.type is defined and menuConfig.type %}
        {% include '@ItechWorldSuluTailwindTheme/menu/_' ~ menuConfig.type ~ '.html.twig'
            with {config: menuConfig} %}
    {% endif %}

    {% block content %}{% endblock %}

    {{ encore_entry_script_tags('app') }}
</body>
```

> The `{% block seo_structured_data %}` block is required for article JSON-LD (schema.org) to appear in the `<head>`. Article templates automatically fill this block with NewsArticle, BlogPosting, or Event structured data, and the page templates with the breadcrumb trail and, on the home page, the identity of the site.

> **Share thumbnail.** `og:image` / `twitter:image` resolve in this order: excerpt image, hero image, then the theme's **Default settings > Images > Sharing > Default share image**. Set that last one and no page is ever shared without a thumbnail. A home page built out of blocks typically has neither of the first two. Do not add your own fallback after these includes: `twitter:card` is derived from the resolved image inside `_twitter_card.html.twig`, so a second set of tags would emit two contradictory `twitter:card` values and crawlers keep the first.

> The bundle also provides `@ItechWorldSuluTailwindTheme/base.html.twig` as a ready-to-extend base template. See **[Custom Integration Guide](doc/custom-integration.md)** for a complete example with SEO, fallback navigation, and more.

### Twig functions

| Function | Returns |
|----------|---------|
| `iw_sulu_tailwind_theme_css_path()` | Web path to the compiled theme CSS |
| `iw_sulu_tailwind_theme_fonts_link()` | `<link>` tag for the theme's Google fonts, served by the site |
| `iw_sulu_tailwind_theme_menu_config()` | Menu configuration array |
| `iw_sulu_tailwind_theme_footer_config()` | Footer configuration array |
| `iw_sulu_tailwind_theme_tokens()` | Full design tokens array |
| `iw_sulu_tailwind_theme_block_styles()` | Block style configuration |
| `iw_sulu_block_style_template(type, style)` | Resolved template path for a block style (from config) |
| `iw_sulu_tailwind_theme_block_template(type, style)` | Guaranteed-existing block style template (from disk, with fallbacks) |
| `iw_sulu_tailwind_theme_heading_tag(tag, default)` | Sanitized heading tag (h1..h6) for configurable block title levels |
| `iw_sulu_tailwind_theme_format_date(date, format?)` | Localized date string (ICU formatting) |
| `iw_sulu_tailwind_theme_reading_time(content)` | Estimated reading time in minutes |
| `iw_sulu_tailwind_theme_author_name(authorBlock)` | Resolved author name (custom/contact/organization) |
| `iw_sulu_tailwind_theme_article_style(type)` | Active page style for an article type |
| `iw_sulu_tailwind_theme_listing_style()` | Active listing style (grid/list/cards) |

The global variable `iw_sulu_tailwind_theme` is available in all templates and contains the active theme tokens.

> The article functions are only available when `article_templates.enabled: true`.

> See **[Twig Reference](doc/twig-reference.md)** for the full API, return types, and token structure.

### CLI commands

```bash
# Install a single preset theme
php bin/adminconsole iw-sulu:theme:install <preset-name>

# Install and assign to a webspace
php bin/adminconsole iw-sulu:theme:install <preset-name> --webspace=website

# Install all preset themes at once
php bin/adminconsole iw-sulu:theme:install --all

# Recompile CSS for a specific theme (or all)
php bin/adminconsole iw-sulu:theme:compile
php bin/adminconsole iw-sulu:theme:compile --theme=corporate

# Export a theme to a portable JSON file (--output=- writes to stdout)
php bin/adminconsole iw-sulu:theme:export corporate --output=theme.json

# Import a theme file, as a new theme or over an existing one
php bin/adminconsole iw-sulu:theme:import theme.json
php bin/adminconsole iw-sulu:theme:import theme.json --replace=corporate

# Sync the Google Fonts catalog (requires API key)
php bin/adminconsole iw-sulu:theme:sync-fonts

# Download the Google fonts of every theme, for the site to serve them (deploy time)
php bin/console iw-sulu:theme:fonts-download

# Migrate from isActive to multi-webspace (upgrade from previous version)
php bin/adminconsole iw-sulu:theme:migrate-webspaces

# Run integration diagnostics (theme, CSS, assets, article bundle,
# per-site appearance choices naming a site their article left, buttons
# naming a style their site's theme does not define, and settings or title
# words naming a gradient their theme does not define)
php bin/adminconsole iw:tailwind-theme:check

# Create a set of demo pages showing every block and its variants
php bin/adminconsole iw-sulu:theme:demo-content
php bin/adminconsole iw-sulu:theme:demo-content "Test Blocks" --minimal
```

See **[Demo content](doc/demo-content.md)** for what gets created and how to remove it.

> Export and import also have buttons in the admin, and an API a script can call.
> See **[Moving a theme between installations](doc/theme-transfer.md)** - including
> why media references stay behind.

### Security

The bundle registers two types of security contexts:

* **Theme catalog**: `sulu.iw_sulu_tailwind_theme.themes` with VIEW, ADD, EDIT, and DELETE permissions (Themes CRUD).
* **Per-webspace theme assignment**: `sulu.iw_sulu_tailwind_theme.{webspaceKey}.themes` with VIEW and EDIT permissions. Controls who can see and modify the "Theme" tab for each webspace.

Configure role access in **Settings > Roles**. After upgrading, make sure to update roles to include the new per-webspace security contexts.

## Upgrading from previous versions

### Upgrading to multi-webspace support

This version replaces the global `isActive` theme activation with per-webspace theme assignment. Follow these steps:

```bash
# 1. Update the bundle
composer update itech-world/sulu-tailwind-theme-bundle

# 2. Migrate existing active theme to all webspaces (BEFORE schema update)
php bin/adminconsole iw-sulu:theme:migrate-webspaces

# 3. Update the database schema (creates new table, drops isActive column)
php bin/adminconsole doctrine:schema:update --force

# 4. Clear the cache
php bin/adminconsole cache:clear
```

After upgrading:
- Update admin roles in **Settings > Roles** to include the new per-webspace security contexts (`sulu.iw_sulu_tailwind_theme.{webspaceKey}.themes`), otherwise the "Theme" tab will be invisible.
- The admin JS assets need to be rebuilt (`npm run build` in `assets/admin/`).

## Documentation

The theme compiles design tokens into **CSS custom properties** and exposes data through **Twig functions** and a **global variable**. Your custom templates and CSS automatically adapt when the active theme changes.

| Document | Description |
|----------|-------------|
| [Screenshots](doc/screenshots.md) | Visual overview of the admin interface (colors, typography, buttons, blocks, menu) |
| [Page Templates](doc/page-templates.md) | Modular architecture, creating custom templates, block types, XInclude fragments |
| [Events and agendas](doc/events.md) | The `iw_events` smart content provider, the Twig functions, and the listing page in agenda mode |
| [Structured data](doc/structured-data.md) | The JSON-LD of news items and blog posts (dates, authors and their links, publisher), the identity of the site on its home page, the breadcrumb trail |
| [CSS Variables Reference](doc/css-variables.md) | All CSS custom properties: colors, palettes, typography, borders, buttons, menu |
| [Block Variants](doc/css-api/block-variants.md) | `.iw-variant--N` classes, `--iw-variant-*` variables, auto-styled elements, separator styles, `.iw-button--variant` |
| [Gradients](doc/gradients.md) | Named gradients used like colors: stops, overlay, the solid fallback, how they are stored and compiled |
| [Button Hover Effects](doc/button-effects.md) | Catalog of composable hover effects (shadow, transform, opacity, duration, easing) |
| [Twig Reference](doc/twig-reference.md) | All Twig functions, global variable `iw_sulu_tailwind_theme`, token structure |
| [Title editor](doc/title-editor.md) | Multi-line titles with highlighted words: the `iw_theme_title_editor` field type, its stored syntax, and the classes behind it |
| [Button and pictogram fields](doc/button-field.md) | A whole button (link, style, pictogram, display) or a pictogram in one property: the `iw_theme_button` and `iw_theme_icon_picker` field types, their resolution and the `components/_button.html.twig` partial |
| [Tailwind Integration](doc/tailwind-integration.md) | Theme bridge setup, available tokens, custom colors, manual setup, Tailwind 4.x compatibility |
| [Custom Integration Guide](doc/custom-integration.md) | Custom CSS, Twig components, block templates, PHP services |
| [Extending the theme configuration](doc/extensibility.md) | Adding your own admin fields (`custom_*` namespaces) and contributing CSS through `ThemeCompileEvent` |
| [Consent](doc/consent.md) | Third-party embeds that load nothing until allowed: the `window.iwConsent` contract, the third-party services inventory, and ready-made adapters (Axeptio, Tarteaucitron, Klaro, Cookiebot, Didomi) |
| [Code block security](doc/code-block-security.md) | What the sandbox protects against and what it costs, the `allow_unsandboxed` opt-in, and what you accept by enabling it |
| [Form block](doc/form-block.md) | SuluFormBundle mode vs custom Twig template, the shipped bridge template and how to override it, handling a submission on a cached page with `FormSubmissionHandler`, dev-only diagnostics |
| [Cloudflare Turnstile](doc/turnstile.md) | Opt-in anti-spam field for SuluFormBundle forms: install, keys, test keys, light/dark handling |
| [Articles on several sites](doc/multi-site-articles.md) | Picking a colour variant per site on an article published on more than one, how it is stored, and what a slug missing from the other theme falls back to |
| [Menus](doc/menus.md) | Menu types, configuration, and customization |
| [Error page](doc/error-page.md) | Styled 404, 410, 403 and 500 pages in the site's layout: one line in the webspace, block and text overrides, local testing |
| [Footer](doc/footer.md) | Footer layouts (columns/centered/minimal), footer colors, social snippet, adding a project zone |
| [Moving a theme between installations](doc/theme-transfer.md) | Export/import a theme as a JSON file: admin buttons, console commands, the API, and why images do not travel |

## Architecture

```
SuluTailwindThemeBundle/
├── config/
│   ├── forms/              # Sulu admin form XMLs (7 tabs)
│   ├── lists/              # Sulu admin list XML
│   ├── templates/
│   │   ├── pages/          # Page template XML (uses <type ref="..."/>)
│   │   ├── blocks/         # Global block type definitions (17 types)
│   │   ├── blocks-code/    # Code block, sandboxed variant (default)
│   │   ├── blocks-code-open/ # Code block + unsandboxed opt-in variant
│   │   └── fragments/      # Shared property fragments (reference)
│   └── services.yaml       # Service definitions
├── src/
│   ├── Admin/              # ThemeAdmin, WebspaceThemeAdmin (navigation, views, security)
│   ├── Command/            # CLI commands (install, compile, sync-fonts, fonts-download, migrate-webspaces, check)
│   ├── Controller/Admin/   # REST API controllers (themes, webspace-theme assignment)
│   ├── DataFixtures/       # Preset theme fixtures
│   ├── Entity/             # ThemeConfig, WebspaceTheme Doctrine entities
│   ├── EventSubscriber/    # Auto-recompile on save
│   ├── Repository/         # ThemeConfigRepository, WebspaceThemeRepository
│   ├── Service/            # ThemeCompiler, ThemeProvider, GoogleFontsResolver, GoogleFontsCatalog
│   └── Twig/               # ThemeExtension
├── templates/              # Twig templates (blocks, menus, base)
├── translations/           # Admin translations (fr, en, de)
├── assets/                 # Frontend assets (Stimulus controllers, CSS)
└── public/js/              # Admin React components
```

### Running the tests

```bash
composer install
vendor/bin/phpunit
```

The suite is mostly contract tests: they read the templates, the form XML and
the compiled CSS to check things that no single file can enforce on its own.

One of them parses the admin JavaScript. Those components are compiled by the
host application and never here, so a syntax error in this repository would
otherwise surface as a broken admin build in someone else's project. It needs a
parser, which CI installs and you can install too:

```bash
npm install --no-save @babel/parser
```

Without it the test **skips**, so a contributor with no JavaScript toolchain
does not get a red suite over a check they cannot run - and CI still has the
guarantee.

Note the plain `npm install` at the root rather than through
`public/js/package.json`: that one declares peer dependencies on React and
sulu-admin-bundle, which npm would try to resolve for a check that needs
neither.

## Available translations

* English
* French
* German

## 🐛 Bug and Idea

See the [open issues](https://github.com/steeven-th/SuluTailwindThemeBundle/issues) for a list of proposed features (and known issues).

## 💰 Support me

You can buy me a coffee to support me **this plugin is 100% free**.

[Buy me a coffee](https://www.buymeacoffee.com/steeven.th)

## 👨‍💻 Contact

<a href="https://steeven-th.dev"><img src="https://avatars.githubusercontent.com/u/82022828?s=96&v=4" width="50"></a>
<a href="https://x.com/ThomasSteeven2"><img src="./doc/images/x.webp" width="50" alt="x.com"></a>
<a href="https://www.linkedin.com/in/steeven-thomas-221b02b8/"><img src="./doc/images/linkedin.png" width="50" alt="Linkedin"></a>

## 📘&nbsp; License

This bundle is under the [MIT License](LICENSE).
