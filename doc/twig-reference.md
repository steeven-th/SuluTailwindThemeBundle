# Twig Reference

The SuluTailwindThemeBundle provides Twig functions and a global variable to access theme data in your templates.

## Twig functions

### `iw_sulu_tailwind_theme_css_path()`

Returns the web-accessible path to the compiled CSS file for the active theme.

```twig
{% set themeCssPath = iw_sulu_tailwind_theme_css_path() %}
{% if themeCssPath is not empty %}
    <link rel="stylesheet" href="{{ themeCssPath }}">
{% endif %}
```

**Returns:** `string` — e.g. `/iw-theme/css/theme-1-abc123ef.css`, or empty string if no active theme.

---

### `iw_sulu_tailwind_theme_icon()`

Renders one icon of the theme library as inline SVG.

The library is [Heroicons](https://heroicons.com/) 2.2.0, shipped with the
bundle under MIT, in two weights of the same 324 icons. Editors pick from it
through Sulu's icon overlay, which reads the very same files, so what is picked
and what is rendered cannot drift apart.

```twig
{{ iw_sulu_tailwind_theme_icon('arrow-right') }}
{{ iw_sulu_tailwind_theme_icon(iconName, 'solid', {class: 'iw-icon w-5 h-5'}) }}
```

**Parameters:**

| Name | Type | Default | Purpose |
|---|---|---|---|
| `name` | `string\|null` | — | The icon name, as stored by the admin (e.g. `arrow-right`). |
| `style` | `string\|null` | `outline` | The weight: `outline` or `solid`. Anything else falls back to `outline`. |
| `attributes` | `array` | `{}` | Attributes for the `<svg>`, typically a class. An attribute already on the icon is replaced, not duplicated. |

**Returns:** `string` (HTML safe) — the SVG markup, or an **empty string** when
the icon does not exist. Nothing is rendered rather than a placeholder, so a
page whose icon disappeared upstream keeps its layout.

**Why inline rather than an `<img>` or a CSS mask.** Every Heroicon paints
itself with `currentColor`: inlined, it takes the colour of the text around it.
That is what makes one icon read correctly on a primary button, on a dark
variant and inside a link, without a colour setting or a rule of its own.

> The name indexes a file and comes from stored content, so it is validated
> rather than trusted: anything that is not a plain icon name renders nothing.

---

### `iw_sulu_tailwind_theme_has_icon()`

Whether an icon exists in the library, for a template deciding on the markup
around it - a gap, a wrapper - without rendering it twice.

```twig
{% if iw_sulu_tailwind_theme_has_icon(iconName) %}
    <span class="iw-button__icon">{{ iw_sulu_tailwind_theme_icon(iconName) }}</span>
{% endif %}
```

**Returns:** `bool`

---

### `iw_sulu_tailwind_theme_fonts_link()`

Returns the `<link>` tag loading the Google fonts of the theme. The site serves them itself (see [Google fonts served by the site](../README.md#google-fonts-served-by-the-site)), so no request reaches Google:

```twig
{{ iw_sulu_tailwind_theme_fonts_link()|raw }}
```

**Returns:** `string` (HTML safe), e.g.:
```html
<link rel="stylesheet" href="/iw-theme/fonts/3a8969a28eeaa4fe.css">
```

With `fonts.self_host: false`, or while the files cannot be fetched, it falls back to Google's stylesheet and its two preconnects:
```html
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap">
```

> The function is marked `is_safe: ['html']`, so `|raw` is optional but recommended for clarity.

---

### `iw_sulu_tailwind_theme_tokens()`

Returns the complete design tokens array for the active theme.

```twig
{% set tokens = iw_sulu_tailwind_theme_tokens() %}
{{ tokens.colors.primary }}                            {# → #1a73e8 #}
{{ tokens.typography.assignments.body.size }}           {# → 1rem #}
{{ tokens.typography.assignments.h1.weight }}           {# → 700 #}
```

**Returns:** `array` — Full token structure (see [Token structure](#token-structure) below).

---

### `iw_sulu_tailwind_theme_menu_config()`

Returns the menu configuration for the active theme.

```twig
{% set menu = iw_sulu_tailwind_theme_menu_config() %}
{% if menu is not empty and menu.type is defined %}
    Menu type: {{ menu.type }}
    Animation: {{ menu.animation }}
{% endif %}
```

**Returns:** `array` with keys:

| Key | Type | Description |
|-----|------|-------------|
| `type` | `string` | `navbar`, `burger`, or `megamenu`. A stored `sidebar` or `fullscreen` is read as `burger` (side panel, full-screen panel) |
| `animation` | `string` | `none`, `slide`, or `fade` |
| `megamenuSource` | `string` | Data source for mega menu: `'native'` (page tree) or `'snippet'` (manual structure). Only used when `type` is `megamenu`. Default: `'native'` |
| `clickParentPage` | `string` | Parent page access mode: `'none'`, `'split'`, or `'selflink'` (default: `'none'`) |
| `clickParentPageNavbar` | `bool` | Adds a self-link to parent page in navbar submenus (default: `false`) |
| `childLevels` | `int` | Number of sub-menu levels to display (1 to 4) |
| `displayLogoDesktop` | `bool` | Show logo on desktop |
| `displayLogoMobile` | `bool` | Show logo on mobile |
| `displayMenuDesktop` | `bool` | Show menu on desktop |
| `displayLanguageSwitcher` | `bool` | Show the language switcher (languages come from the webspace XML, not from here) |
| `languageSwitcherLabel` | `string` | `code`, `native` or `translated` (default: `code`) |
| `languageSwitcherPosition` | `string` | `both` (default), `bar` or `panel`. Only honoured by `burger` |
| `displayBarActions` | `bool` | Show the bar actions of the `iw_theme_menu_actions` snippet (default: `false`) |
| `barActionsBreakpoint` | `string` | `md`, `lg` (default) or `xl`: the width under which the burger moves its bar actions into the panel |
| `buttonPaddingY`, `buttonPaddingX`, `buttonFontSize` | `int` | Size of the menu buttons in pixels. Unset: 10, 20 and 14 |
| `panelLayout` | `string` | Burger panel: `full` (default) or `side` |
| `panelSide` | `string` | Side of a side panel: `left` or `right` (default) |
| `panelWidth` | `int` | Width in pixels (200-960) of a side panel, or of the links zone beside a picture. Unset: `288` on a side, `480` beside a picture |
| `panelImage` | `array` | Picture of a full-screen panel (`{id}`) |
| `panelImageFrom` | `string` | `md`, `lg` (default) or `xl`: the width the picture shows from |
| `panelContentPosition` | `string` | `auto` (default), `image`, `center` or `bar` |
| `panelL1Size` | `string` | `normal` (default) or `large` |
| `displayMenuMobile` | `bool` | Show menu on mobile |
| `colors` | `array` | Menu color tokens (`bg`, `text`, `textHover`, `textActive`, `secondBg`, `secondText`, `secondTextHover`, `thirdBg`, `thirdText`, `thirdTextHover`, `fourthBg`, `fourthText`, `fourthTextHover`, `chevron`, `secondChevron`, `thirdChevron`, `fourthChevron`, `divider`, `burgerOpen`, `burgerClose`, `socialMedia`, `socialMediaHover`, `transparentText`, `transparentBurger`) |
| `logo` | `string\|null` | Path to logo image |
| `siteName` | `string\|null` | Site name for display |

---

### `iw_sulu_tailwind_theme_language_label(locale, format, displayLocale)`

Labels a locale for display, used by the menu language switcher.

```twig
{{ iw_sulu_tailwind_theme_language_label('fr') }}                     {# FR #}
{{ iw_sulu_tailwind_theme_language_label('fr', 'native') }}           {# Français #}
{{ iw_sulu_tailwind_theme_language_label('en', 'translated', 'fr') }} {# Anglais #}
```

**Arguments:**

| Argument | Type | Description |
|----------|------|-------------|
| `locale` | `string` | The locale to label (`fr`, `pt_BR`, ...) |
| `format` | `string` | `code` (default), `native`, or `translated` |
| `displayLocale` | `string\|null` | For `translated`: the locale to translate into. Defaults to the current request |

**Returns:** `string` — never empty for a non-empty locale. A locale ICU does not
know falls back to its uppercase short code.

The locales themselves come from Sulu's `localizations` view parameter, built from
the webspace XML. See [Language switcher](menus.md#language-switcher).

---

### `iw_sulu_tailwind_theme_block_styles()`

Returns the block style configuration (layout variations per block type).

```twig
{% set blockStyles = iw_sulu_tailwind_theme_block_styles() %}
{% set textStyles = blockStyles.text.styles|default([]) %}
{# → [{key: 'one_column', label: '...', twig: '...', default: true}, ...] #}
```

**Returns:** `array` keyed by block type name, each containing a `styles` array.

---

### `iw_sulu_block_style_template(blockType, styleKey)`

Returns the Twig template path for a specific block style.

```twig
{# Get template for a specific style #}
{% set template = iw_sulu_block_style_template('text_images', 'overlay') %}

{# Get the default style template #}
{% set template = iw_sulu_block_style_template('gallery') %}

{% if template %}
    {% include template with { ... } %}
{% endif %}
```

**Parameters:**
- `blockType` (`string`) — Block type identifier (e.g. `text`, `text_images`, `gallery`)
- `styleKey` (`string|null`) — Style key. If `null`, returns the default style.

**Returns:** `string|null` — Twig template path, or `null` if not found.

> **Note:** this reads the stored block-styles **configuration**. For rendering
> a block, prefer `iw_sulu_tailwind_theme_block_template()` below, which resolves
> against the **actual template files on disk** and always returns an existing
> template.

---

### `iw_sulu_tailwind_theme_block_template(blockType, style)`

Resolves a block type and style to a **guaranteed-existing** style template,
used by the shared block dispatcher (`components/_blocks.html.twig`). Unlike
`iw_sulu_block_style_template()` (which reads the stored configuration, and can
drift from the shipped templates), this checks the real files under
`templates/blocks/<type>/` and never points to a missing template.

Resolution order:
1. The explicit `style`, when its `_style_<style>.html.twig` exists.
2. The curated per-type default (a good-looking baseline).
3. The first style available on disk (safety net for unknown or newly added
   blocks).

```twig
{% for contentBlock in blocks %}
    {% set templatePath = iw_sulu_tailwind_theme_block_template(blockType, contentBlock.style|default('')) %}
    {% if templatePath is not null %}
        {% include templatePath with contentBlock %}
    {% endif %}
{% endfor %}
```

This makes blocks created **without a style** (imports, programmatic content,
AI-generated pages via SuluContentAiBundle) or carrying a **legacy/unknown**
style value render safely instead of breaking the whole page with
`Unable to find one of the following templates: …/_style_default.html.twig`.

**Parameters:**
- `blockType` (`string`) — Block type identifier (e.g. `text`, `article_carousel`)
- `style` (`string|null`) — Selected style, or empty/`null` when the block has none

**Returns:** `string|null` — Namespaced Twig template name, or `null` only when
the block type has no renderable style at all (dispatcher then skips it).

---

### `iw_sulu_tailwind_theme_location_address(location)`

Formats the structured address of a Sulu `location` value as a multi-line string
(`number street\ncode town\ncountry`), skipping the empty parts. Used by the
location block styles, the CTA location accessory and the form location widget
for both the displayed address and the map POI popup.

```twig
{% set formattedAddress = iw_sulu_tailwind_theme_location_address(location) %}

{% if formattedAddress is not empty %}
    <p class="whitespace-pre-line">{{ formattedAddress }}</p>
{% endif %}
```

**Parameters:**
- `location` (`array|null`) — The Sulu location value (`lat`, `long`, `street`, `number`, `code`, `town`, `country`)

**Returns:** `string` — The formatted address, or an empty string when no address field is filled.

---

### `iw_sulu_tailwind_theme_card_hover_classes(base, isLink, inBlock = true, image = true)`

Returns the hover classes of a card: `{base}--hover`, plus
`{base}--image-{effect}` unless the image effect is `none`. Returns an empty
string for a card that is not a link when the theme keeps the hover for the
cards with a link. The settings come from **Blocks > Cards** for a card drawn
by a block, from the **Cards** tab otherwise.

A project template drawing cards of its own calls it to follow the same
settings as the bundle cards:

```twig
<a href="{{ url }}" class="iw-card {{ iw_sulu_tailwind_theme_card_hover_classes('iw-card', true, false) }}">…</a>
```

**Parameters:**
- `base` (`string`) — The card class the modifiers derive from, e.g. `iw-card`
- `isLink` (`bool`) — Whether the card is a link as a whole
- `inBlock` (`bool`) — `true` for a card drawn by a block, `false` for one outside blocks
- `image` (`bool`) — `false` for a card that never holds an image

**Returns:** `string` — The classes, or an empty string.

---

### `iw_sulu_tailwind_theme_radius_class(context, blockValue)`

Returns the CSS class to emit for a radius context. When the block field holds
a value (e.g. `rounded-md`), it is returned as-is; when the field is empty
("Theme default" in the admin), the matching theme-default utility class
(`iw-radius--paragraph` / `iw-radius--card` / `iw-radius--image`) is returned,
which resolves to the theme borders config via CSS custom properties without
baking the value into the rendered HTML.

```twig
{% set cardRadiusClass = iw_sulu_tailwind_theme_radius_class('card', cardRadius|default('')) %}
<div class="iw-my-card {{ cardRadiusClass }}">…</div>
```

**Parameters:**
- `context` (`string`) — The radius context: `paragraph`, `card` or `image`
- `blockValue` (`string|null`) — The per-block Tailwind class override, if any

**Returns:** `string` — The CSS class to emit.

---

### `iw_sulu_tailwind_theme_effective_radius(context, blockValue)`

Resolves the **effective** Tailwind radius class for a radius context: the
block value when set, otherwise the actual value from the theme borders
config (`paragraphRadius`, `cardRadius`, `imageRadius` — image falls back to
card). Use it for structural decisions that depend on whether a real radius
is in effect (wrap an image, switch a card to image-bleed…). The result is
baked into the rendered HTML at render time.

```twig
{% set effectiveCardRadius = iw_sulu_tailwind_theme_effective_radius('card', cardRadius|default('')) %}
{% set hasCardRadius = effectiveCardRadius is not empty and effectiveCardRadius != 'rounded-none' %}
```

**Parameters:**
- `context` (`string`) — The radius context: `paragraph`, `card` or `image`
- `blockValue` (`string|null`) — The per-block Tailwind class override, if any

**Returns:** `string` — The effective Tailwind class (e.g. `rounded-lg`), or an empty string when none.

---

### `iw_sulu_tailwind_theme_image_sizes(shares)`

Writes the `sizes` of an image laid out in the page container, from the share of the container it takes per breakpoint. Above the widest container (1536px) the share becomes a fixed number of pixels. Gutters and gaps are ignored, so the value errs on the large side: a slightly larger file, never a blurry one.

```twig
{# A grid of three cards: one per row, two from 640px, three from 1024px #}
{% include '@ItechWorldSuluTailwindTheme/blocks/common/_image.html.twig' with {
    media: media,
    format: 'iw_theme_16_9',
    sizes: iw_sulu_tailwind_theme_image_sizes({640: 1/2, 1024: 1/3}),
} only %}
{# → (min-width: 1536px) 512px, (min-width: 1024px) 34vw, (min-width: 640px) 50vw, 100vw #}
```

**Parameters:**
- `shares` (`array`) - Share of the container (0 to 1) keyed by the minimum viewport width it applies from. Key `0` is the share on the smallest screens, the full width when absent.

**Returns:** `string` - The `sizes` value.

### `iw_sulu_tailwind_theme_split_image_sizes(mediaRatio, fallback, fromLg)`

The same for the media zone of a two-zone block (text and images, form, accordion), from its **Media ratio** setting: `1-3` is a third of the row, `auto` at most 40%. The zones split at 768px, or at 1024px with `fromLg` (`iw-split-cols--from-lg`). The value is handed down through `_widget.html.twig` and `_image_slider.html.twig` as `imageSizes`.

```twig
{% include '@ItechWorldSuluTailwindTheme/blocks/common/_widget.html.twig' with {
    widget: widget,
    imageSizes: iw_sulu_tailwind_theme_split_image_sizes(mediaRatio|default(''), '1-2', true),
} only %}
```

### `iw_sulu_tailwind_theme_image_srcset(media, format, extension)`

The `srcset` of a media in a format, for one output extension (`avif`, `webp`, or empty for the original one), from the [width variants](#width-variants-and-srcset) of the format. Returns `null` when the format has none, when a thumbnail is missing, or when the media was cropped by hand in that format. The image partial calls it, a template rarely needs to.

### `iw_sulu_tailwind_theme_media_notice(media)`

What an image tells the visitor about itself: `{credit, origin}`. `credit` is
the **Credits** field of the media, or its **Copyright** when empty, `null`
when both are. `origin` is `ai_generated` or `ai_modified` for an image the
media form declares as such, `null` otherwise and whenever the `media.ai_label`
project setting is off. The image partial calls it. A template laying an image
of its own (a background, a component sizing it in `raw` mode) passes the
result to `components/_media_notice.html.twig`, inside the positioned box of
the image (see [Credits and AI label](css-api/images.md#credits-and-ai-label)).
It reads the credit mode and the corner from the theme, `creditMode` and
`position` override them:

```twig
<div class="my-banner"> {# position: relative #}
    {# ... the image ... #}
    {{ include('@ItechWorldSuluTailwindTheme/components/_media_notice.html.twig', {
        notice: iw_sulu_tailwind_theme_media_notice(media),
    }, with_context = false) }}
</div>
```

### `iw_sulu_tailwind_theme_image_ratio(value, fallback)`

Resolves an image ratio picked in the admin into the Sulu image format cut to
it, the CSS ratio and the `.iw-ratio--*` box suffix. Every template cropping an
image to a picked ratio goes through it (galleries, text and images, page hero,
article card), so a ratio is declared once, in `ImageRatioCatalog`, instead of
in a table per template.

The value is read in any spelling the forms store: `3_4` (blocks, page hero),
`3:4` (Cards tab), `3/4` or `3-4` (template parameters). `a` is the A series
poster ratio (A4, A5: 1:√2). A ratio a project adds through an `iw_ratio_*`
format is stored, and read, under its format key (see
[Ratios an editor can pick](css-api/images.md#ratios-an-editor-can-pick)).

```twig
{% set pickedRatio = iw_sulu_tailwind_theme_image_ratio(imageFilter|default(''), '4_3') %}
{% include '@ItechWorldSuluTailwindTheme/blocks/common/_image.html.twig' with {
    media: media,
    format: pickedRatio.format,
    ratio: pickedRatio.token,
} only %}
```

**Parameters:**
- `value` (`string|null`) - The stored ratio
- `fallback` (`string|null`) - The ratio used when the value is empty, `original` or unknown: the calling style's usual one. `null` returns `null` instead, for a style that keeps the natural ratio then (the page hero)

**Returns:** `array|null` - `key` (`3_4`), `format` (`iw_theme_3_4`), `css` (`3 / 4`, for an `aspect-ratio` declaration), `token` (`3-4`, the `.iw-ratio--*` suffix) and `portrait` (`bool`).

| Key | Format | Box |
|---|---|---|
| `16_9` | `iw_theme_16_9` | `.iw-ratio--16-9` |
| `4_3` | `iw_theme_4_3` | `.iw-ratio--4-3` |
| `1_1` | `iw_theme_1_1` | `.iw-ratio--1-1` |
| `3_4` | `iw_theme_3_4` | `.iw-ratio--3-4` |
| `a` | `iw_theme_a_series` | `.iw-ratio--a` |

---

### `iw_sulu_tailwind_theme_button_slug(stored)`

Resolves a stored button style to a slug the theme actually defines, falling
back to its first button. For the places that put the style INTO a class name
of their own - the carousel and timeline arrow modifiers - where an empty value
would render `--button-` and match nothing.

A plain button does not need this: it renders `iw-button--variant` when it has
no style of its own, and the stylesheet paints that alias from the variant, or
from the theme's first button outside any variant.

Never write a slug into a template. Every theme names its own buttons, so a
hard-coded `primary` matches the themes that happen to use that name and leaves
the button unstyled everywhere else.

```twig
{% set arrowStyle = iw_sulu_tailwind_theme_button_slug(variantConfig.buttonStyle|default('')) %}
```

**Parameters:**
- `stored` (`mixed`) — The style stored on the block or the variant, plain or naming a choice per site

**Returns:** `string` — A slug the theme defines, or an empty string when it defines no button.

---

### `iw_sulu_tailwind_theme_site_value(stored)`

Reduces a stored appearance value to what applies on the site being rendered.

An article can be published on several sites, each running a different theme,
and the editor can then pick a colour variant or a button style per site. The
stored value is a plain string until that happens, and a map afterwards. The
resolver functions above already do this reduction, so this one is for the
templates that put a stored value straight into a class name of their own,
where no resolver stands in the way.

A plain value comes back untouched, so a template calling this keeps working on
every page and every single-site article.

```twig
{% set style = iw_sulu_tailwind_theme_site_value(cta.style|default('')) %}
<a class="{{ style ? 'iw-button--' ~ style : 'iw-button--variant' }}">
```

See [Articles on several sites](multi-site-articles.md).

**Parameters:**
- `stored` (`mixed`) — The stored value, plain or naming a choice per site

**Returns:** `mixed` — The value that applies on the site being rendered.

---

### `iw_sulu_tailwind_theme_button(content, view)`

Reads an `iw_theme_button` field into what `components/_button.html.twig`
renders: `url`, `label` (title attribute of the link, then title of the page or
media, then URL), `target`, `rel`, `newTab`, `style`, `icon`, `iconOnly`.

```twig
{% set button = iw_sulu_tailwind_theme_button(content.cta, view.cta) %}
{% include '@ItechWorldSuluTailwindTheme/components/_button.html.twig' with {button: button} only %}
```

**Parameters:**
- `content` (`mixed`): the resolved content of the field
- `view` (`mixed`): the view of the field, holding the stored link

**Returns:** `array|null`, null when there is nothing to link to (link blank, page deleted or unpublished). See [Button and pictogram fields](button-field.md).

---

### `iw_sulu_tailwind_theme_link(content, view, forceNewTab)`

Reads a Sulu 3 `link` field into the parts of an anchor.

Sulu 3 resolves a link in two halves. The content holds the final URL as a
string, already localized, so it goes into `href` as it is (no
`sulu_content_path`). The view holds the stored data at the same path:
`provider`, `href`, `target`, `title`, `rel`. Reading `link.url` as under
Sulu 2 always yields null.

A link Sulu could not resolve (deleted or unpublished page, removed media)
comes back as its raw structure, and the function returns `null`: render
nothing rather than a link to `#`. A new tab always gets `noopener noreferrer`,
added to any `rel` the editor set.

The macros of `components/_link_macros.html.twig` print the attributes and the
screen reader hint for a new tab:

```twig
{% import '@ItechWorldSuluTailwindTheme/components/_link_macros.html.twig' as links %}
{% set link = iw_sulu_tailwind_theme_link(item.link, itemView.link|default(null)) %}
{% if link %}
    <a {{ links.attrs(link) }}>{{ item.title }}{{ links.new_tab_hint(link) }}</a>
{% endif %}
```

**Parameters:**
- `content` (`mixed`) - The field's content value
- `view` (`mixed`) - The field's view value, optional
- `forceNewTab` (`bool`) - Open in a new tab whatever the link says, for a field with its own "new tab" checkbox. Default `false`

**Returns:** `array|null` - `{url, target, rel, title, provider, newTab}`, or `null` when there is nothing to link to.

---

### `iw_sulu_tailwind_theme_nav_state(url)`

Tells whether a menu link leads to the page being displayed or to one of its
ancestors. Pass the URL the anchor prints (`sulu_content_path(item.url)`, or
`link.url` for a resolved `link` field).

The comparison works on whole path segments and ignores a trailing slash and a
`.html` suffix. The home page is never an ancestor, `/news` never matches
`/newsletter`, and an absolute URL to another host never matches. Sulu's own
`sulu_page_navigation_is_active()` does none of that: it matches the item path
anywhere in the request path.

The macros of `menu/_nav_macros.html.twig` turn the answer into markup:

```twig
{% import '@ItechWorldSuluTailwindTheme/menu/_nav_macros.html.twig' as nav %}
{% set href = sulu_content_path(item.url) %}
{% set state = iw_sulu_tailwind_theme_nav_state(href) %}
<a href="{{ href }}"{{ nav.current(state) }} class="iw-menu__text{{ nav.state_class(state) }}">{{ item.title }}</a>
```

`nav.current()` prints `aria-current="page"` on the page itself only,
`nav.state_class()` adds `iw-menu__item--current` or `iw-menu__item--ancestor`,
and `nav.branch_class()` marks the button opening a branch that leads to the
page.

**Parameters:**
- `url` (`string|null`) - The link URL, relative or absolute

**Returns:** `string|null` - `'current'`, `'ancestor'`, or `null` (also outside a request).

---

### `iw_sulu_tailwind_theme_padding_class(context, blockValue)`

Resolves the padding class a block puts on one of its edges: the block value
when set, otherwise the `iw-padding--*` utility the theme stylesheet defines.
Leaving the value in the theme is what lets a change of theme move every block
that never chose a padding, with no content to migrate.

Empty and zero are different answers. `pt-0` is a block refusing any padding
and it keeps winning over a theme that has one.

```twig
{% set ptClass = iw_sulu_tailwind_theme_padding_class('top', paddingTop|default('')) %}
```

**Parameters:**
- `context` (`string`) — The edge: `top`, `bottom` or `lateral`
- `blockValue` (`string|null`) — The per-block Tailwind class, if any

**Returns:** `string` — The class to render, e.g. `pt-8` or `iw-padding--top`.

---

### `iw_sulu_tailwind_theme_effective_padding(context, blockValue)`

Resolves the **effective** padding class, theme default included. The class
rendered by the function above may be a utility only the stylesheet can
resolve, so anything that has to reason about the padding needs this instead.
The block wrapper does: it drops the radius of a block whose edges reach the
viewport, and decides that from the lateral padding. Reading the raw value
there treats "follow the theme" as "no padding".

```twig
{% set effLatPad = iw_sulu_tailwind_theme_effective_padding('lateral', paddingLateral|default('')) %}
{% set hasLatPad = effLatPad is not empty and effLatPad != 'px-0' %}
```

**Parameters:**
- `context` (`string`) — The edge: `top`, `bottom` or `lateral`
- `blockValue` (`string|null`) — The per-block Tailwind class, if any

**Returns:** `string` — The effective Tailwind class, e.g. `px-5`.

---

### `iw_sulu_tailwind_theme_upcoming_events(limit, options)`

The next events of the site, soonest first, for a template that shows an agenda without offering a setting for it.

```twig
{% for event in iw_sulu_tailwind_theme_upcoming_events(3) %}
    <a href="{{ event.url }}">{{ event.title }}</a>
{% endfor %}

{# Narrowed #}
{{ iw_sulu_tailwind_theme_upcoming_events(4, {categories: ['agenda'], tags: ['festival']}) }}
```

| Argument | Type | Default | Description |
|---|---|---|---|
| `limit` | int | 3 | How many at most |
| `options` | map | `{}` | `categories`, `tags`, `templates`, `webspace`, `locale` |

Returns the same item shape a smart content property hands you, so the card partials read it as it is. An event stays listed until it is over, not until it has begun. Returns an empty list rather than raising when there is no locale to resolve.

An editor who should pick the events gets a smart content property instead, on the `iw_events` provider, which reads the same dates. See [Events and agendas](events.md).

### `iw_sulu_tailwind_theme_past_events(limit, options)`

The other half of the calendar, most recent first, for an archive page. Same arguments and same return as above.

### `iw_sulu_tailwind_theme_event_datetime(date)`

An event date as ISO 8601, with the offset of the site's `events.timezone`, for structured data. The time is kept as the editor typed it, only the offset is added: 9:00 on 12 November in `Europe/Paris` gives `2026-11-12T09:00:00+01:00`, and 9:00 on 2 July gives `+02:00`.

```twig
<time datetime="{{ iw_sulu_tailwind_theme_event_datetime(content.startDate) }}">
```

Use it instead of `|date('c')` on `startDate` and `endDate`: the `date` filter prints the time in PHP's zone, UTC in most containers, and the offset is then wrong. Returns an empty string when there is no date. See [Events and agendas](events.md#timezone).

### `iw_sulu_tailwind_theme_event_offer(content, pageUrl)`

The schema.org `Offer` of an event, ready to be put under `offers` in its JSON-LD: the price (0 for a free event, none for a paid event with no amount), the site's `events.currency`, the registration link or `pageUrl` when there is none, and `availability: InStock`. See [Events and agendas](events.md#price-and-registration).

### `iw_sulu_tailwind_theme_event_price(content)`

The price of a paid event as the visitor reads it, in the locale of the page and the site's currency ("15,00 €" in French). Returns an empty string for a free event or a paid event with no amount: print "Free" yourself, from `content.isPaid`.

### `iw_sulu_tailwind_theme_schema_party(entry)`

An author, organizer or performer block entry as a schema.org `Person`, or `Organization` for a Sulu organization, with its full name and its `url` when there is one. Returns `null` for an entry without a name. Used by the JSON-LD of events and articles.

```twig
{% set organizer = iw_sulu_tailwind_theme_schema_party(content.organizer|first) %}
```

### `iw_sulu_tailwind_theme_author_url(entry)`

The web address of an author, organizer or performer: the URL typed for a free name, or the **Website** of the Sulu contact or organization card. A bare host is completed with `https://`, anything else that is not an http(s) address gives an empty string.

### `iw_sulu_tailwind_theme_site_identity_graph(locale)`

The JSON-LD of the home page: the entity of the **Site identity** snippet assigned to the current site, and the `WebSite` it publishes, in one `@graph`. Returns `null` when the site assigns no snippet to the `iw_theme_site_identity` area or the snippet has no name. Rendered by `seo/_jsonld_site_identity.html.twig`. See [Site identity](structured-data.md#site-identity).

```twig
{% set graph = iw_sulu_tailwind_theme_site_identity_graph(app.request.locale) %}
```

### `iw_sulu_tailwind_theme_site_identity_publisher(locale)`

The same entity as the `publisher` of an article: its `@type`, `@id`, `name`, `url` and `logo`. Returns `null` without an identity, in which case `seo/_jsonld_article.html.twig` falls back to the site name of the theme menu.

### `iw_sulu_tailwind_theme_is_homepage(resource)`

Whether the `resource` a page template receives is the home page of its site, the root of the page tree. False for any other page, and for an article.

### `iw_sulu_tailwind_theme_color_scheme(variant, hasBackground)`

Tells whether a block variant renders on a **light** or a **dark** surface. Meant
for third-party widgets that live in an iframe and therefore cannot inherit the
theme through CSS — they only accept a light/dark hint. The variant's background
color is resolved to its final hex value (the same one the compiler emits) and
its luminance decides. When the color cannot be resolved (a translucent overlay,
an unknown reference), the result is `auto` so the widget follows the visitor's
own `prefers-color-scheme` rather than a wrong guess.

The Cloudflare Turnstile field uses it — see [Cloudflare Turnstile](turnstile.md).

```twig
{% set scheme = iw_sulu_tailwind_theme_color_scheme(variant|default(null), showBackground ?? true) %}
<div data-theme="{{ scheme }}">…</div>
```

**Parameters:**
- `variant` (`mixed`) — The stored block variant (slug or legacy index)
- `hasBackground` (`bool`, default `true`) — Whether the block actually paints the variant background; when `false` the page background decides instead

**Returns:** `string` — `light`, `dark` or `auto`.

> Two companion functions exist for the form bridge, and you only need them when you
> override it with your own template:
>
> - `iw_sulu_tailwind_theme_with_color_scheme(formView, scheme)` attaches the resolved
>   scheme to a Symfony `FormView`, so the form theme's field blocks can read it through
>   `form.parent.vars.iw_color_scheme`. It exists because variables passed to
>   `form(view, {…})` never reach child widgets.
> - `iw_sulu_tailwind_theme_reusable_form(formView)` returns a view that can be rendered
>   right now: unchanged the first time, and an independent copy with suffixed HTML ids
>   afterwards. This is what lets two blocks of a page show the same form — see
>   [The same form in several blocks](form-block.md#the-same-form-in-several-blocks).

---

### `iw_sulu_tailwind_theme_focus_class(focusPointX, focusPointY, mode)`

Builds the CSS focus class for a media focus point. Sulu stores the focus point
on a 3×3 grid (X and Y each in `0..2`, where `0` = left/top, `1` = center,
`2` = right/bottom). Returns `focus-img-X-Y` (`object-position` on an `<img>`) or
`focus-bg-X-Y` (`background-position` on a CSS background) — both defined in
`app.css`. When the point is unset (`null`) or out of range it returns an empty
string, because Sulu already applies the focus point server-side when cropping
outbound formats: the class is only a client-side safety net for images cropped
in the browser (`object-cover` / `background-image`).

The unified image partial applies this automatically. Call it directly only for
CSS backgrounds:

```twig
{% set bgFocus = iw_sulu_tailwind_theme_focus_class(media.focusPointX, media.focusPointY, 'bg') %}
<div class="iw-hero__bg {{ bgFocus }}">…</div>
```

**Parameters:**
- `focusPointX` (`int|string|null`) — Media focus point X (`0..2`), or `null` when unset
- `focusPointY` (`int|string|null`) — Media focus point Y (`0..2`), or `null` when unset
- `mode` (`string`) — Positioning target: `img` (object-position) or `bg` (background-position)

**Returns:** `string` — The focus class, or an empty string when the point is unset or invalid.

---

### `iw_sulu_tailwind_theme_heading_tag(tag, default)`

Sanitizes a configurable heading tag to a safe HTML heading element. Block
titles expose an editor-configurable level (`titleTag`: h2/h3/h4, h2 by
default) so a block can fit the page outline; the value may also come from
imported or programmatic content, so anything outside `h1..h6` falls back to
`default`. Used when rendering a dynamic `<{{ tag }}>` element.

```twig
{% set titleTag = iw_sulu_tailwind_theme_heading_tag(titleTag|default('h2')) %}
<{{ titleTag }} class="iw-block__title">{{ title }}</{{ titleTag }}>
```

Block subtitles are intentionally rendered as `<p class="iw-block__subtitle">`
(a tagline is not a heading, which keeps the document outline clean); the
heading typography is restored via CSS.

**Parameters:**
- `tag` (`string|null`) — The requested tag (e.g. `h3`)
- `default` (`string`) — Fallback tag when `tag` is empty or invalid (default `h2`)

**Returns:** `string` — A safe heading tag name (`h1`..`h6`).

---

### `iw_sulu_tailwind_theme_title_markup(text)`

Renders a title stored by the `iw_theme_title_editor` field type. Titles are
stored as **plain text** carrying a small, closed syntax:

| Stored | Rendered | Color source |
|--------|----------|--------------|
| `[[word]]` | `<span class="iw-highlight">word</span>` | `highlight` token of the block variant, falling back to `--color-accent` |
| `[[accent:word]]` | `<span class="iw-text--accent">word</span>` | the named palette color |
| `[[primary-700:word]]` | `<span class="iw-text--primary-700">word</span>` | the named palette color, at that shade |
| a real newline | `<br>` | n/a |

Everything else is literal. The function escapes the stored text **before**
inserting any tag, so no user-supplied HTML can reach the page: there is no
incoming markup to sanitize, and content coming from the API or an import is
as safe as content typed in the admin. That is why it is declared
`is_safe: html` and templates never need `|raw`.

The color NAME is what gets stored, never a hex value. Recoloring `primary` in
the admin therefore recolors every title already using it, with no content
migration. See [`css-api/transverse.md`](./css-api/transverse.md#text-color-utilities)
for the generated classes.

```twig
{# Anywhere a stored title is printed #}
<h1 class="iw-page-hero__title">{{ iw_sulu_tailwind_theme_title_markup(heroTitle) }}</h1>
<h2 class="iw-block__title">{{ iw_sulu_tailwind_theme_title_markup(title) }}</h2>
```

A marker naming a colour gets that colour, wherever the title sits. One with no
colour follows the block variant, or the theme accent outside one. Which buttons
an editor is offered is decided by `title_editor` in the bundle config, not here.

The function took a second argument until 3.0.0, false in every block template,
which discarded an explicit colour. See [`upgrade-3.0.0.md`](./upgrade-3.0.0.md).

**Parameters:**
- `text` (`string|null`) - The stored title

**Returns:** `string` - HTML, safe to print unescaped.

---

### `iw_sulu_tailwind_theme_title_text(text)`

Strips a title down to its bare text: markers are removed (their content is
kept) and line breaks collapse to single spaces. For anywhere a title must be
plain - a `<title>` tag, a meta description, an `alt` attribute, an aria-label.

```twig
<title>{{ iw_sulu_tailwind_theme_title_text(heroTitle) }}</title>
```

The result is **not** escaped: it feeds attributes and meta tags, which Twig
escapes on its own, and escaping here would double-encode them.

**Parameters:**
- `text` (`string|null`) - The stored title

**Returns:** `string` - The title without markers or line breaks.

---

### `iw_sulu_tailwind_theme_unique_id(prefix)`

Generates an id that is unique within the current rendering. Sulu content blocks
carry no stable identifier, yet some markup needs one: grouping
`<details name="…">` so a single accordion panel stays open at a time, wiring
`aria-labelledby`, or scoping a style rule to one block instance.

The counter is per-request, so the same page always renders the same ids —
unlike a random value, which would churn the HTML on every render. Ids are only
ever compared within one document; they are not stable across requests.

```twig
{% set baseId = iw_sulu_tailwind_theme_unique_id('accordion') %}
<details id="{{ baseId }}-1" name="{{ baseId }}">…</details>
```

**Parameters:**
- `prefix` (`string`) — Short identifier prefix, sanitized to `[a-z0-9-]` (default `iw`)

**Returns:** `string` — The unique id (e.g. `iw-accordion-1`).

---

### `iw_sulu_tailwind_theme_next_form_index()`

Numbers the form block about to render, starting at `1`. The form block calls it
for you and hands the result to the included template as `formIndex`, so you only
need this function when you render the block's content yourself.

The number is the rank of the form block in the page, counted across both modes
of the block. It exists because a page can hold two form blocks pointing at the
same project template, which would otherwise emit the same HTML ids twice - see
[Form block → What the included template receives](form-block.md#what-the-included-template-receives).

Like `iw_sulu_tailwind_theme_unique_id()`, the counter is per-request: the same
page always renders the same numbers, worker runtimes included.

**Returns:** `int` - The 1-based rank of the form block in the current rendering.

---

### `iw_sulu_tailwind_theme_form_status(formIndex)`

The outcome of the submission a form block is showing, when it is showing one.

`FormSubmissionHandler` answers a submission by redirecting back to the page with
`?iw_form=<index>&iw_form_status=sent|error`, which is what gets the request past
the proxy cache. This reads it back for the block being rendered, so a template
asks "was I just submitted?" instead of parsing the query string - and a page
holding two forms only confirms the one that was posted.

```twig
{% if iw_sulu_tailwind_theme_form_status(formIndex|default(1)) == 'sent' %}
    {% include '@ItechWorldSuluTailwindTheme/forms/_success.html.twig' with { … } only %}
{% endif %}
```

**Parameters:**
- `formIndex` (`int`) - The rank of the form block, as handed to the included template

**Returns:** `string|null` - `sent`, `error`, or `null` when this block was not the one submitted.

See [Hand the submission to the bundle](form-block.md#hand-the-submission-to-the-bundle).

---

### `iw_sulu_tailwind_theme_turnstile_site_key()`

The Cloudflare Turnstile site key, for a form written in Twig template mode. The
SuluFormBundle mode gets its widget from a form field, which a hand-written
form cannot use; without this, a project would have to declare the key a second
time next to the one the bundle already forwards to pixelopen.

You rarely call it directly - include
`@ItechWorldSuluTailwindTheme/forms/_turnstile.html.twig`, which uses it and
renders the widget - see [Cloudflare Turnstile](turnstile.md#in-twig-template-mode).

Only the public site key is exposed, never the secret one.

**Returns:** `string|null` - The site key, or `null` when Turnstile is off or unconfigured.

---

### `iw_sulu_tailwind_theme_turnstile_status()`

How usable the Turnstile configuration actually is: `off`, `ready`, `missing_key`
(enabled with no key: no widget, and a server-side check that refuses every
submission) or `test_key` (enabled with Cloudflare's "always passes" key: a
challenge that protects nothing). The last two are logged as warnings in
production, and `missing_key` is also shown on the page in `dev`.

The widget partial calls it for you - reach for it directly only to render
something of your own around it.

**Returns:** `string` - `off`, `ready`, `missing_key` or `test_key`.

See [Keys in production](turnstile.md#keys-in-production-and-the-two-ways-it-goes-wrong-silently).

---

### `iw_sulu_tailwind_theme_consent_mode()`

How the current site hands consent to the embeds that wait for it: `placeholder`,
`delegated` or `none`, read from the `consent.mode` setting for the webspace being
served. An unknown value reads as `placeholder`. The embed frame calls it itself,
so a block only says whether its content waits. See [Consent](consent.md).

```twig
{% if iw_sulu_tailwind_theme_consent_mode() == 'delegated' %}
    {# the cookie manager decides #}
{% endif %}
```

**Returns:** `string`

---

### `iw_sulu_tailwind_theme_third_party_services()`

The services the **Third-party services** snippet of the current site lists, in
its order and in the language of the page, each described by the bundle, the
`consent.services` setting and the snippet. For an adapter feeding a cookie
manager that shows the list in its own panel. Empty when no snippet is assigned
to the `iw_theme_third_party_services` area. See
[Consent](consent.md#the-third-party-services-inventory).

```twig
<div {{ stimulus_controller('cookie-consent', {
    services: iw_sulu_tailwind_theme_third_party_services(),
}) }}></div>
```

**Returns:** `array` - a list of `{key, label, company, policy, cookies, purpose}`

---

### `iw_sulu_tailwind_theme_third_party_service(key)`

What to tell a visitor about one service, as the consent placeholder does: the
same fields, plus `declared`, which says whether the snippet lists it (`null`
when the site assigns no snippet). A service nothing describes gets its key as
label and empty fields.

```twig
{% set youtube = iw_sulu_tailwind_theme_third_party_service('youtube') %}
{{ youtube.company }} {# Google Ireland Limited #}
```

**Returns:** `array` - `{key, label, company, policy, cookies, purpose, declared}`

---

### `iw_sulu_tailwind_theme_search_url()`

The search page URL of the current site, or `null` when the project did not wire
Sulu's website search (the `sulu_search.website_search` route **and** a `search`
template in the webspace). Used by the [error page](error-page.md) to offer a
search field on a 404 or a 410 only where it leads somewhere.

```twig
{% set searchUrl = iw_sulu_tailwind_theme_search_url() %}
{% if searchUrl %}
    <form role="search" action="{{ searchUrl }}"><input type="search" name="q"></form>
{% endif %}
```

**Returns:** `string|null`

---

### `iw_sulu_tailwind_theme_embed_url(url)`

Validates the URL of an embedded frame **before it reaches an `src` attribute**.
This is the security-critical step of the iframe block: a `javascript:` URL in an
iframe `src` executes in the page context.

Accepts `https` only (an `http` frame inside an `https` page is blocked as mixed
content anyway), rejects credentials in the URL and control characters, and
applies the optional `blocks.iframe.allowed_hosts` allowlist.

```twig
{% set embedUrl = iw_sulu_tailwind_theme_embed_url(url|default('')) %}
{% if embedUrl is not null %}
    {# render the frame #}
{% endif %}
```

Returning `null` rather than throwing lets the template skip the frame: a
mistyped URL should never take a whole page down.

**Parameters:**
- `url` (`string|null`) — The URL entered by the editor

**Returns:** `string|null` — The URL when safe to embed, `null` otherwise.

---

### `iw_sulu_tailwind_theme_code_mode(unsandboxedRequested, code)`

Resolves how a code block's pasted markup must be executed. Delegates to
`CodeBlockPolicy`, which enforces that **an editor-facing setting may only add
restriction, never remove it**: without the project-level
`blocks.code.allow_unsandboxed` opt-in, a stored `unsandboxed` value is ignored.

```twig
{% set mode = iw_sulu_tailwind_theme_code_mode(unsandboxed|default(false), code) %}
```

**Parameters:**
- `unsandboxedRequested` (`bool`) — The block's "unsandboxed" checkbox
- `code` (`string|null`) — The pasted markup, checked against the length limit

**Returns:** `string` — `sandboxed`, `raw`, or `too_long`.

See [`code-block-security.md`](./code-block-security.md) for the full model.

---

### `iw_sulu_tailwind_theme_code_srcdoc(code, inheritStyles, autoHeight)`

Builds the document served to the sandboxed iframe of a code block. The markup is
wrapped rather than passed through, for the two reasons that otherwise make
sandboxing impractical:

- the compiled theme stylesheet is linked in, so the widget inherits the site's
  colors and fonts instead of rendering unstyled (a frame with an opaque origin
  can still fetch subresources by absolute URL);
- a `ResizeObserver` is injected that posts the content height to the parent,
  where the `embed_resize` controller applies it — a sandboxed frame cannot
  resize its parent on its own.

The pasted markup is emitted verbatim: sanitizing here would defeat the purpose
of the block, and the sandbox — not escaping — is what contains it. Escaping
happens once, when the returned string is written into the `srcdoc` attribute.

**Parameters:**
- `code` (`string`) — The pasted markup
- `inheritStyles` (`bool`) — Link the theme stylesheet (default `true`)
- `autoHeight` (`bool`) — Inject the height reporter (default `true`)

**Returns:** `string` — The full HTML document.

---

### `iw_sulu_tailwind_theme_has_form_bundle()`

Tells whether SuluFormBundle is installed. The form block checks it before including
the bridge template that renders a selected form: a template Twig never includes is
never compiled, so the form helpers it calls cannot break a project without the bundle.

**Returns:** `bool`

---

### `iw_sulu_tailwind_theme_form_submitted(formView)`

Tells whether *this* form was just submitted successfully — i.e. whether the current
request is the one following SuluFormBundle's `?send=true` redirect, **and** the id in
that redirect is this form's. Two form blocks on one page therefore do not both confirm.

**Parameters:**
- `formView` (`FormView`) — What `single_form_selection` resolves to

**Returns:** `bool`

---

### `iw_sulu_tailwind_theme_form_success_text(formView)`

The message to show for a submitted form: the rich text an editor typed in the form's
admin settings for the current locale, or the translated
`iw_sulu_tailwind_theme.form_success_default` when that field is empty. Never returns an
empty string — a successful submission must never be silent.

Render it with `|raw`: the source is a rich text editor in the admin.

```twig
{% if iw_sulu_tailwind_theme_form_submitted(suluForm) %}
    <div class="iw-form-success" id="iw-form-{{ iw_sulu_tailwind_theme_form_id(suluForm) }}" role="status">
        {{ iw_sulu_tailwind_theme_form_success_text(suluForm)|raw }}
    </div>
{% else %}
    {{ form(suluForm) }}
{% endif %}
```

**Parameters:**
- `formView` (`FormView`) — What `single_form_selection` resolves to

**Returns:** `string` — HTML

---

### `iw_sulu_tailwind_theme_form_id(formView)`

The SuluFormBundle id of the form a view renders, read from the `formId` hidden field.
Used to build the `iw-form-{id}` anchor the success redirect points at.

**Parameters:**
- `formView` (`FormView`) — What `single_form_selection` resolves to

**Returns:** `int|null` — `null` when the view is not a dynamic form

---

### `iw_sulu_tailwind_theme_template_exists(name)`

Tells whether a template can be loaded, so a template can pick between a project
override and a bundled default — or report a missing file — instead of relying on
`ignore missing`, which turns a typo into silence.

```twig
{% if iw_sulu_tailwind_theme_template_exists(twigTemplate) %}
    {% include twigTemplate %}
{% elseif app.environment == 'dev' %}
    <p class="iw-block-form__notice">{{ 'iw_sulu_tailwind_theme.form_template_missing'|trans({'%template%': twigTemplate}) }}</p>
{% endif %}
```

**Parameters:**
- `name` (`string`) — Template name, e.g. `forms/contact.html.twig` or a `@Bundle/...` path

**Returns:** `bool`

---

## Partial: `blocks/common/_image.html.twig`

The single rendering point for every content image. Emits a `<picture>` with
progressive `avif`/`webp` `<source>` elements and a fallback `<img>`. The
`avif`/`webp` thumbnail keys only exist when the server imagine driver can encode
them, so each `<source>` is conditional and degrades cleanly to the original
format — no broken URLs. The focus point is applied automatically from the media.

```twig
{# Cropped to a ratio, lazy, with lightbox #}
{{ include('@ItechWorldSuluTailwindTheme/blocks/common/_image.html.twig', {
    media: media,
    format: 'iw_theme_16_9',
    ratio: '16/9',
    lightbox: true,
    radiusClass: iw_sulu_tailwind_theme_radius_class('image', imageRadius|default('')),
}) %}

{# Hero (LCP) rendered eagerly, natural height #}
{{ include('@ItechWorldSuluTailwindTheme/blocks/common/_image.html.twig', {
    mediaId: heroImageId,
    format: 'iw_theme_hero',
    loading: 'eager',
    fetchpriority: 'high',
}) %}
```

**Parameters:**
- `media` (`object`) — Resolved media object (preferred).
- `mediaId` (`int`) — Media id, resolved via `sulu_resolve_media` when `media` is absent.
- `format` (`string`, default `iw_theme_16_9`) — Sulu format key.
- `alt` (`string`) — Alt text override (defaults to the media title). Pass `''` for purely decorative backgrounds.
- `ratio` (`string`) — Aspect-ratio token (`16/9`, `4-3`, `1:1`…). When set the image is cropped (`object-cover`) inside an `iw-ratio--X-Y` box; when omitted it keeps its natural height. `/` and `:` are normalised to `-`.
- `cover` (`bool`, default `false`) — Fill the parent with `object-cover` instead of natural height (backgrounds, carousel slides). Pass the sizing via `pictureClasses` (e.g. `absolute inset-0 w-full h-full`). Ignored when `ratio` is set.
- `lightbox` (`bool`, default `false`) — Wrap in a glightbox link.
- `showName` (`bool`, default `false`) — Use the media title as the lightbox caption.
- `sizes` (`string`, default `100vw`) - The width the image takes in the layout, as an HTML `sizes` value. Only emitted when the format has [width variants](#width-variants-and-srcset). Build it with [`iw_sulu_tailwind_theme_image_sizes`](#iw_sulu_tailwind_theme_image_sizesshares) rather than by hand.
- `loading` (`string`, default `lazy`) — `lazy` or `eager` (heroes / LCP images).
- `fetchpriority` (`string`, omitted by default) - `high`, `low` or `auto`. Give `high` to the image likely to be the LCP only (the bundle does it on page and article heroes). It is not derived from `eager`: galleries, carousels and the menu load eagerly too, and a high priority on every one of them ranks none above the others.
- `focusMode` (`string`, default `img`) — `img` applies the focus class on the `<img>`; `none` disables it.
- `raw` (`bool`, default `false`) — Component-owned mode: the `<picture>` is transparent (`display:contents`) and the `<img>` gets **no** sizing utilities, so the caller's own CSS classes fully control layout. Only the avif/webp sources and the focus class are injected. Use for heroes / components that already have dedicated CSS (and JS) targeting the `<img>`. Ignores `ratio`/`cover`.
- `itemprop` (`string`) — Schema.org `itemprop` emitted on the `<img>` (e.g. `image` for article heroes).
- `radiusClass` (`string`) — Radius class applied on the `<picture>` wrapper (adds `overflow-hidden`).
- `classes` (`string`) — Extra classes on the `<img>`.
- `pictureClasses` (`string`) — Extra classes on the `<picture>`.

See [`doc/css-api/images.md`](css-api/images.md) for the `iw-ratio--*` and `focus-*` CSS classes.

#### Image formats

The bundle registers its own Sulu image formats (`config/image-formats.xml`, prepended into `sulu_media.image_format_files`), so they are available to any project installing it — no configuration needed. Every format crops around the media focus point, and Sulu derives the `.webp` / `.avif` variants the partial serves.

| Format key | Size | Mode | Used by |
|---|---|---|---|
| `iw_theme_16_9` | 1920×1080, also 640 and 1280 wide | outbound | Default format, banners, cards |
| `iw_theme_4_3` | 1200×900, also 600 wide | outbound | 4:3 cards and galleries |
| `iw_theme_1_1` | 800×800, also 400 wide | outbound | Square cards and galleries |
| `iw_theme_3_4` | 600×800, also 300 wide | outbound | Portrait cards and galleries |
| `iw_theme_a_series` | 600×849, also 300 wide | outbound | A series posters (A4, A5: 1:√2) in cards and galleries |
| `iw_theme_hero` | 1920×800, also 768 and 1280 wide | outbound | Article and page heroes |
| `iw_theme_gallery_thumb` | 400×300 | outbound | Gallery thumbnails |
| `iw_theme_mega_card` | 400×250 | outbound | Mega-menu image cards |
| `iw_theme_menu_curtain` | 1200×1400 | outbound | Picture of the full-screen burger panel (a part of the screen, portrait) |
| `iw_theme_avatar` | 200×200 | outbound | Author avatars |
| `iw_theme_logo_desktop` | 1200×400 | inset | Header logo (covers the 200px height setting on a high-density screen) |
| `iw_theme_logo_mobile` | 800×400 | inset | Mobile header logo |
| `iw_og_image` | 1200×630 | outbound | `og:image`, `twitter:image`, JSON-LD |

> `iw_og_image` also serves the theme-wide fallback thumbnail set in **Default settings > Images > Sharing > Default share image** (`iw_sulu_tailwind_theme.components_shareDefaultImage`), used when a page carries neither an excerpt image nor a hero image.

> The partial falls back to the original file when a format key is unknown (`media.thumbnails[format]|default(media.url)`). That degrades silently — the page still renders, but with the full-size uncropped file and no WebP/AVIF. If images look oversized, check that the format key exists.

**Do not redeclare these keys** in your project's `config/image-formats.xml`: Sulu throws `Media format with key "…" already exists!` at compile time when the same key is defined twice with different settings. To use other dimensions, declare your own key and pass it through the partial's `format` parameter.

#### Width variants and srcset

A Sulu format has a single size, so a square card displayed 384 pixels wide would still download the 800 pixel file. The content formats therefore come with smaller versions of the same ratio, declared as formats of their own: the key of the format followed by `_w` and the width (`iw_theme_1_1_w400`). The partial finds them on its own and emits a `srcset` with width descriptors on the `<img>` and on each `avif` / `webp` `<source>`, plus a `sizes`. The browser downloads the smallest file covering the displayed width.

- **Variants are discovered, not listed.** A project adds one in its own `config/image-formats.xml`, for instance `iw_theme_16_9_w960` at 960×540, and every image in `iw_theme_16_9` offers it. A variant must keep the ratio of its format (`ImageSrcsetTest` checks the bundle's).
- **They are `internal="true"`,** out of the crop tool of the media library: a crop is stored per format key and a variant would not follow it. For the same reason a media **cropped by hand** in a format keeps its single size there, its crop always shown.
- **Sulu never enlarges a picture.** A variant wider than the original file comes out at the original size, which only costs a duplicate URL.
- **The `sizes` decides the file.** Without one the partial says `100vw`, never worse than a single size. The bundle's blocks pass the share of the container they take, see [`iw_sulu_tailwind_theme_image_sizes`](#iw_sulu_tailwind_theme_image_sizesshares).

---

### `iw_sulu_tailwind_theme_article_config()`

Returns the article display configuration of the active theme. The result is an
associative array of camelCase keys covering page styles, listing layout, card
appearance and visibility toggles.

```twig
{% set config = iw_sulu_tailwind_theme_article_config() %}
{{ config.listingStyle }}        {# 'grid' | 'list' | 'cards' #}
{{ config.cardSurface }}         {# e.g. 'ref:secondary-50' or 'none' #}
{{ config.cardHoverTransform }}  {# e.g. 'lift' or 'none' #}
```

**Returns:** `array` with the following keys.

| Key | Type | Default | Description |
|---|---|---|---|
| `newsStyle` | string | `classic` | Page layout for news articles |
| `eventStyle` | string | `card_info` | Page layout for event articles |
| `blogStyle` | string | `classic` | Page layout for blog articles |
| `listingStyle` | string | `grid` | Listing layout (`grid`, `list`, `cards`). A listing page may override it |
| `cardImageRatio` | string | `16:9` | Aspect ratio for card images (`16:9`, `4:3`, `1:1`, `3:4`, `a` for A series posters, or a project `iw_ratio_*` format). Not applied by the `list` style, which uses `16:9` unless the listing page picks a ratio. A listing page may override it |
| `cardOrientation` | string | `landscape` | Computed from `cardImageRatio`: `portrait` when width < height, `landscape` otherwise. The listing templates read the orientation of the ratio they actually use instead, which a listing page may override. |
| `cardSurface` | string | `none` | Card background color (color token or `none`) |
| `cardPadding` | string | `1rem` | Inner padding (`0`, `0.5rem`, `1rem`, `1.5rem`, `2rem`) |
| `cardImagePadded` | bool | `true` | When `false`, the image touches the card edges (top + sides in vertical, top + bottom + left in horizontal) and inherits the card radius via `overflow: hidden` |
| `cardBorder` | string | `none` | Card border color (color token or `none`) |
| `cardBorderWidth` | string | `1px` | Border width when `cardBorder` is set |
| `cardBorderStyle` | string | `solid` | Border style (`solid`, `dashed`, `dotted`, `double`) |
| `cardHoverTransform` | string | `none` | Card movement on hover (`none`, `lift`, `lift-strong`, `scale-up`, `scale-down`, `tilt`) |
| `cardHoverImage` | string | `zoom` | Image effect on hover (`none`, `zoom`, `zoom-strong`, `grayscale`, `brightness`) |
| `cardHoverShadow` | string | `none` | Card shadow on hover (`none`, `sm`, `md`, `lg`, `xl`, `glow-primary`, `glow-accent`) |
| `cardHoverBorder` | string | `none` | Border color on hover (color token or `none`) |
| `cardHoverDuration` | string | `300ms` | Transition duration |
| `cardHoverEasing` | string | `ease-out` | Transition timing function (`linear`, `ease-out`, `ease-in-out`, `bounce`) |
| `showDates` | string | `both` | Visibility scope (`hidden`, `page`, `listing`, `both`) |
| `showAuthors` | string | `both` | Visibility scope |
| `showCategories` | string | `both` | Visibility scope |
| `showExcerpts` | string | `listing` | Visibility scope |
| `showBreadcrumbs` | string | `page` | Visibility scope |

The card appearance keys (`cardSurface`, `cardBorder`, `cardHoverTransform`,
`cardHoverImage`, `cardHoverShadow`, `cardHoverBorder`) are consumed by
`templates/articles/common/_article_card.html.twig` to build BEM modifier
classes on the rendered `iw-article-card` element. See
[`css-variables.md`](./css-variables.md) for the matching CSS classes.

---

## Global variable: `iw_sulu_tailwind_theme`

Available everywhere in Twig without any import. Contains the same data as `iw_sulu_tailwind_theme_tokens()`.

```twig
{# Access colors directly #}
{{ iw_sulu_tailwind_theme.colors.primary }}

{# Access block variants #}
{% set variants = iw_sulu_tailwind_theme.blockVariants|default([]) %}
{% set firstVariant = variants[0]|default({}) %}
{{ firstVariant.label }}

{# Access typography #}
{{ iw_sulu_tailwind_theme.typography.assignments.body.size }}
{{ iw_sulu_tailwind_theme.typography.assignments.h1.lineHeight }}
```

---

## Token structure

The `iw_sulu_tailwind_theme` global (and `iw_sulu_tailwind_theme_tokens()` return value) has this structure:

```
iw_sulu_tailwind_theme
├── colors
│   ├── primary         → "#1a73e8"
│   ├── secondary       → "#34a853"
│   ├── accent          → "#fbbc04"
│   ├── background      → "#ffffff"
│   ├── text            → "#202124"
│   ├── link            → "#1a73e8"
│   ├── linkHover       → "#0d47a1"
│   └── border          → "#e5e7eb"
│
├── typography
│   ├── families[]
│   │   ├── {role: "heading", name: "Poppins", source: "google", fallback: "sans-serif"}
│   │   ├── {role: "body", name: "Inter", source: "google", fallback: "sans-serif"}
│   │   └── {role: "accent", name: "...", source: "google", fallback: "serif"}  (optional)
│   ├── assignments
│   │   ├── h1 → {family: "heading", weight: "700", size: "2.5rem", style: "normal", lineHeight: "1.2"}
│   │   ├── h2 → {family: "heading", weight: "600", size: "2rem", style: "normal", lineHeight: "1.25"}
│   │   ├── h3 → { ... }
│   │   ├── h4 → { ... }
│   │   ├── h5 → { ... }
│   │   ├── h6 → { ... }
│   │   ├── body → {family: "body", weight: "400", size: "1rem", style: "normal", lineHeight: "1.5"}
│   │   └── link → {family: "body", weight: "500", size: "1rem", style: "normal", lineHeight: "1.5"}
│   └── scale
│       ├── xs → "0.75rem"
│       ├── sm → "0.875rem"
│       └── ...
│
├── buttons
│   ├── primary   → {bg, text, border, radius, hoverBg, hoverText, hoverBorder}
│   ├── secondary → {bg, text, border, radius, hoverBg, hoverText, hoverBorder}
│   └── accent    → {bg, text, border, radius, hoverBg, hoverText, hoverBorder}
│
├── borders
│   ├── radius → "0.5rem"
│   ├── width  → "1px"
│   └── color  → "#e5e7eb"
│
└── blockVariants[]
    ├── [0] → {label, title, subtitle, paragraph, link, linkHover, list, hr,
    │          blockBg, paragraphBg, cardBg, cardTitle, cardParagraph,
    │          buttonStyle, separatorMode, separatorStyle, separatorImage}
    ├── [1] → { ... }
    └── [2] → { ... }
```
