# Upgrade guide — 3.0.0

3.0.0 is a major release: breaking changes are intentional and **no 2.x data
compatibility layer is shipped**. This document lists what changes for
existing content and themes, section by section.

## Color system overhaul: named palette, slug-based variants & buttons

The color system is rebuilt around unique slugs. The 4 fixed roles become an
open, named palette, and variants and buttons are no longer identified by a
fixed index/role.

### Palette: `tokens.colors` map → ordered list, plus `tokens.textColors`

`tokens.colors` changes from a role→hex map to an **ordered list** of
`{role, slug, value}`:

```jsonc
// before (2.x)
"colors": { "primary": "#1a56db", "secondary": "#475569", "accent": "#F59E0B",
            "background": "#ffffff", "text": "ref:secondary-950", ... }

// after (3.0.0)
"colors": [
  { "role": "primary", "slug": "marine", "value": "#1a56db" },
  { "role": null,      "slug": "rose",   "value": "#ef599a" }   // unlimited brand colors
],
"textColors": { "text": "ref:secondary-950", "link": "ref:primary-700", "linkHover": "ref:primary-800" }
```

- **10 base roles** now exist: `primary, secondary, accent, background, black,
  white, neutral, error, warning, success`. The state roles (`neutral`, `error`,
  `warning`, `success`) are **now admin-configurable** (they were hard-coded).
- Each role is renamable via its `slug`; **brand colors** (unlimited, `role: null`)
  are named by slug only.
- The compiler emits, per color, the stable `--color-<role>` alias **and** the
  `--color-<slug>` alias, each with 11 OKLCH shades. **Always reference
  `--color-<role>` in your own theme CSS** (the slug alias is for readable custom
  CSS and changes when renamed).
- The semantic text assignments (`text`, `link`, `linkHover`) move out of
  `colors` into `tokens.textColors`.

### Block variants: `.iw-variant--<index>` → `.iw-variant--<slug>`

Variants are identified by a stable `slug` instead of their array position.
Custom CSS targeting `.iw-variant--0` must be updated to `.iw-variant--<slug>`.
Existing block content storing a numeric variant index is resolved best-effort
to the variant at that position at render time (no data migration).

### Buttons: 3 fixed roles → unlimited, slug-based

`.iw-button--primary|secondary|accent` become `.iw-button--<slug>`, with any
number of named buttons. `tokens.buttons` changes from a role-keyed map to a
**list** of `{slug, label, ...}`; the shared padding moves to
`tokens.buttonsGlobal`. A block/variant's `buttonStyle` now references a **button
slug** (a legacy `primary`/`secondary`/`accent` value still resolves when a
button keeps that slug).

### Every button style shares the same box (breaking, visual)

A border used to add to the size of a button: with the same padding
everywhere, an outlined style stood taller and wider than a filled one by twice
its border width (44px against 40px with a 2px border). The border is now
taken off the padding, side by side:

```css
padding: max(0px, calc(var(--iw-button-padding-y, 0.75rem) - 2px))
         max(0px, calc(var(--iw-button-padding-x, 1.5rem) - 2px));
```

The padding setting is therefore the actual size of every button, and
outlined buttons shrink by twice their border to match the filled ones. A
layout that relied on the extra size of an outlined button raises
`--iw-button-padding-*` instead.

### Renaming a slug is breaking

A slug is the stable identifier stored in content and refs. Renaming a brand
color, variant or button slug **breaks** the content and `ref:` values that
point to it. Rename deliberately.

Where those identifiers live:

| Kind | Stored as | Where |
|------|-----------|-------|
| variant | `variant: "dark"` | one field per block |
| button style | `buttonStyle: "primary"` | one field per block |
| palette color in a theme setting | `ref:accent-500` | the theme config |
| palette color in a **title** | `[[accent-500:word]]` | inside the text itself |

The last one is the one to watch. The first three are structured fields: a
migration replaces a value and is done. A color used in a title sits **inside a
sentence**, possibly several times per title, across every page and article, so
rewriting it means a search and replace through `templateData`, not a field
update.

**What limits the damage.** The title editor stores the *role* when the color
has one, and only falls back to the slug for a brand color:

```js
// public/js/components/PaletteGrid/PaletteGrid.js
export function colorRefKey(color) {
    return color.role || color.slug;
}
```

So a title using `primary`, `secondary`, `accent` or `background` survives a
slug rename untouched - the same trade-off `ref:` values already make. Only
brand colors, which have no role, are stored by slug and therefore exposed.

**What breaking looks like.** It degrades quietly rather than blowing up: the
`.iw-text--<name>` class is no longer generated, the `<span>` stays in the HTML
with no rule attached, and the word simply inherits the color of its heading.
The highlight is lost, the layout and the copy are not.

If you rename a brand color slug that editors have used in titles, plan a
migration pass over `templateData` alongside the theme config one.

## Cards get a surface of their own (breaking, visual)

Cards read the variant's **paragraph** surface until now, for want of one of
their own. A single value painted two unrelated things - the running text of a
block and the cards of ten others - so filling a card meant tinting every
paragraph with it, and a theme could not have one without the other.

A variant now carries five more settings, under **Cards**:

| Setting | Token key | CSS variable |
|---|---|---|
| Background | `cardBg` | `--iw-variant-card-bg` |
| Title color | `cardTitle` | `--iw-variant-card-title-color` |
| Text color | `cardParagraph` | `--iw-variant-card-paragraph-color` |
| Border | `cardBorder` | `--iw-variant-card-border` |
| Border width | `cardBorderWidth` | `--iw-variant-card-border-width` |

The zone the cards left is now called **Paragraphs**, and drives the running
text alone.

### Nothing falls back any more (breaking, visual)

An unset card fill draws no fill. Not the paragraph one, and not the computed
`--iw-variant-subtle-bg` - the translucent black or white a card used to land
on when `paragraphBg` was empty. That cascade was invisible from the admin: an
editor who configured nothing got a tint they had not asked for and could not
find. What the variant says is now what the card gets.

This is about an *empty* setting. A theme saved before the surface holds no
card setting at all, which is a different thing and reads as such: see below.

`--iw-variant-subtle-bg` keeps its original job - table headers, inline code,
`<pre>` blocks - and is unchanged there.

### A theme already built keeps its cards, upgrade or not

A theme saved before the surface holds no card key at all, and meant the
opposite of what an empty key means now. So the runtime reads the paragraph
value for it: as long as a variant names no card fill, its cards take the
paragraph one, exactly as they did before.

This happens in `VariantResolver`, the single path the compiler, the website
and the admin form all go through, so the three agree. **Nothing has to be run
before deploying**, including where an entrypoint compiles the theme on
start-up.

The distinction is the KEY, never the value. A card fill *cleared* by an editor
is an empty string and stays empty - tinted paragraphs with bare cards is the
whole point of the split, and inheriting over it would put that out of reach.

### Writing the values down

Inheritance keeps a site rendering, it does not let the two surfaces be set
apart: while the card keys are missing they track the paragraph ones, so
clearing the paragraph fill takes the cards with it.

```bash
php bin/adminconsole iw-sulu:theme:migrate-card-surface --dry-run
php bin/adminconsole iw-sulu:theme:migrate-card-surface
php bin/adminconsole iw-sulu:theme:compile
```

It copies `paragraphBg`, `paragraphBorder` and `paragraphBorderWidth` onto the
card keys of every variant that has none, and leaves alone any variant already
naming one. Safe to run twice.

Saving a theme through the admin does the same thing for that theme: the form
shows the inherited value, and writing it makes every key explicit.

The command also names the variants it cannot help: those with no paragraph
fill at all. Their cards used to land on the computed `--iw-variant-subtle-bg`
tint, which is not a stored value and cannot be inherited. Set
**Cards > Background** on them if that tint mattered.

### The accent surface gains a heading colour (new)

A highlighted card, an accent FAQ header - anything on the accent surface - had
one colour for its heading and its text. An ordinary card now lets an editor
set the two apart, so offering a single field here read as a missing setting.

**Accent > Title color** (`accentTitle`, `--iw-variant-accent-title-color`)
fills that gap. Left empty it falls back to **Text color**, which is what the
whole surface used to take, so nothing moves in an existing theme.

The labels of that zone lost their `accent` prefix while we were there -
**Background**, **Title color**, **Text color**, **Border**, **Border width** -
so the accent and card surfaces read the same way. The stored keys are
unchanged.

### The card shadow becomes a geometry (breaking, admin)

**Components > Cards > Shadow** was a list of four named sizes, plus a second
list for the hover state. A size says neither where a shadow falls, how far it
spreads, nor how strong it is, so every theme drew the same one.

Both lists are replaced by a single editor with sliders: horizontal and
vertical offset, blur, spread, opacity at rest, opacity on hover, and how much
the shadow grows under the pointer. The seven values travel as one stored
object, since a Sulu field type returns one value and cannot write into its
neighbours.

**Nothing to run.** A theme still holding `md` is understood and keeps drawing
what `md` drew, in the admin as on the site - the form shows it as sliders
rather than as its defaults, so the first save writes what the theme meant. The
old hover size is carried over as a growth factor.

`glow-primary`, `glow-secondary` and `glow-accent` are no longer offered. A
glow was `0 4px 15px` at 40% in one of three theme colours, which the sliders
reproduce exactly - with any palette colour rather than three, and a blur and a
spread of your choosing.

A theme that had chosen one keeps its halo: the geometry travels with the rest
and the colour is carried onto the site-wide hover colour, until someone picks
another. Unlike the sizes, the glows really applied - article cards wore them
as a modifier class - so dropping them silently would have taken away an effect
a site had asked for.

**Inside a block, the variant decides, and nothing else.** A variant that names
no shadow colour draws no shadow - the site-wide colour never leaks into a block
it did not ask for, the same rule the card fill follows. The colour under
**Components > Cards** answers for the cards no variant reaches: an article
listing page carries none.

A CSS override (`--iw-card-shadow-color`) still comes first, for a project
singling out one block.

This is also why a theme that never named a colour now draws no card shadow at
all. Set **Cards > Shadow colour** on the variants that should have one, and
under **Components > Cards** for the cards outside any block.

### A shadow can now appear on hover alone (breaking, visual)

The hover shadow hung off `.iw-card--shadow`, the class the block's **Shadow**
checkbox puts on a card. Ticking the box gave a permanent shadow *and* a hover
one, leaving it unticked gave neither - the arrangement most sites want was out
of reach.

The hover shadow now applies to every card. A theme that wants none sets the
hover opacity to zero.

Article cards join the rest here too: their hover shadow came from a modifier
class driven by a setting of its own, so an article card and a cards block on
the same page could cast different shadows from one intent.

### Card shadows reach the stylesheet, and take a colour (fixed)

Two settings did nothing until now. **Components > Cards > Hover shadow** was
offered by the form since the beginning and emitted nowhere, so picking one
changed no card on any page. And its strongest step, `xl`, was defined in no
table, so choosing it emitted nothing at all - the two bugs hid one another.

Both are fixed, and one setting now feeds the four variables the card families
read (`--iw-card-shadow-hover`, plus the document, linked-page and testimonial
ones), so two families side by side lift the same way.

A variant also carries **Cards > Shadow colour** (`cardShadowColor`,
`--iw-variant-card-shadow-color`). A shadow detaches a card from its background
the way a border does, and a border was already settable there - a dark variant
used to lose its black shadow in its own background with no way to lighten it.

Only the colour is local. The chain ends on the original black, so a theme that
sets nothing keeps exactly the shadows it had.

### Testimonial cards lose their hairline (breaking, visual)

The `--cards` style of the testimonial block painted no background at all and
drew a `1px` border of its own in the separator colour. It was the one card no
variant could fill, and the one that framed itself whether the editor had asked
for a frame or not.

It takes the card surface now, like every other card. On a theme that set no
card border, those cards lose their outline: set **Cards > Border** and
**Border width** on the variant to get it back, and **Cards > Background** to
fill them - which was never possible before.

`--iw-testimonial-border` still exists and still colours both the card border
and the author separator, so a project overriding it needs no change.

The rest of the block follows the theme too, where it used to hold literals of
its own:

- the **hover** reads `--iw-cards-hover-duration`, `-easing` and `-transform`,
  and the shadow `--iw-card-shadow-hover`, all four from **Components > Cards**.
  These cards now lift like the others, and honour `prefers-reduced-motion`,
  which they ignored
- the **rating stars** take `--color-accent` when filled and `--color-border`
  when empty, instead of a fixed yellow and grey. Set
  `--iw-testimonial-rating-star-filled` to keep a colour of your own

### Text colours need a class

The fill and the border come from the block's own cascade and need nothing.
The two text colours are emitted per variant against `.iw-surface--card`,
because the variant colours headings and running text with rules that plain
inheritance cannot beat.

Every card of the bundle carries the class already. A **custom block** drawing
its own card has to add it:

```twig
<div class="my-card iw-surface--card">
```

Without it the fill applies and the text on it silently keeps the colour picked
against the block background. A card put forward carries `iw-surface--accent`
instead, never both.

### Overriding in CSS

The per-block hooks are unchanged, only what sits behind them moved:

```css
/* before */
background-color: var(--iw-document-card-bg, var(--iw-variant-paragraph-bg, var(--iw-variant-subtle-bg)));
/* after */
background-color: var(--iw-document-card-bg, var(--iw-variant-card-bg, transparent));
```

A project setting `--iw-document-card-bg` or `--iw-card-bg` needs no change.

---

## Block cards get a tab of their own (breaking, admin, visual)

The Cards tab of the default settings used to reach some blocks and not
others: the text sizes reached the cards, documents, testimonials, linked pages
and article blocks, the shadow shape most of them, the ratio and the padding
only the article blocks. Nobody could tell what a setting would change.

The rule is now one sentence: a block reads its own settings, its variant and
the **Blocks** tab, nothing else.

- **Admin**: a **Blocks** tab of the first row holds **Variants** (formerly a
  tab of its own), **Defaults** (formerly *Default settings > Blocks*, plus
  the block and surface paddings formerly under *Spacing and radius*, now
  called *Radius*) and a new **Cards** sub-tab. The Cards tab of the default
  settings becomes **Cards outside blocks**. The old admin addresses
  (`/variants`, `/defaults/blocks`) are gone, with no redirect.
- **Blocks > Cards** sets the shape of every card a block draws: title and text
  sizes, padding, image ratio, margin around the image, image hover effect, hover movement and timing, shadow shape. The colours stay in
  the variants.
- **Padding** is the space between the edge of a card and its text. *As the
  block* keeps the padding each card family ships with, *Per variant* drops it
  on the cards a variant paints neither a background nor a border on, and a
  value applies to every card family through `--iw-block-card-padding`. There
  is no zero: on a painted card it glued the text to the edge.
- **Margin around the image**: *Automatic* (flush with the card edges when the
  card has no radius, inside the padding otherwise, the previous behaviour),
  *As the padding*, *None* (flush with the card edges) or a length, which
  pulls the image out of the padding while the text keeps its own. The article
  list, article carousel and linked pages blocks can override it. A flush
  image is cut by the card, so its top corners follow the card border, and
  keeps rounded bottom corners unless the variant draws a card border, the
  banner of the cards block included.
- **Copy buttons**: each of the two card tabs has one copying the other into
  it, after a confirm.

Every block section carries the class `iw-block`, where the theme gives each
`--iw-cards-*` and `--iw-article-card-*` variable its Blocks > Cards value, or
`initial` so the card falls back to its own default. Colours of the Cards tab
are reset there too: inside a block, the variant decides.

### Writing the values down

A theme saved before has nothing in Blocks > Cards, so its block cards would
fall back to the field defaults. Copy what they used to borrow:

```bash
php bin/adminconsole iw-sulu:theme:migrate-block-cards --dry-run
php bin/adminconsole iw-sulu:theme:migrate-block-cards
php bin/adminconsole iw-sulu:theme:compile
```

It copies the text sizes, the image ratio, the hover and the shadow shape. It
never overwrites a value already set, so it can run twice.

### What still changes after the migration (breaking, visual)

- **Article cards in blocks** took their padding from the Cards tab. They now
  keep 1rem unless Blocks > Cards sets one: the padding is not copied, since
  in Blocks > Cards it reaches every card family.
- **Article grids and carousels in blocks** take the component gap of
  Blocks > Defaults, like every other grid of a block, instead of the card gap
  of the Cards tab.
- **Article cards in blocks** now take the hover movement of Blocks > Cards.
  They had none.
- **Linked page cards** take the hover movement and the image hover effect of
  Blocks > Cards.

## Radius split: `paragraphImageRadius` → `paragraphRadius` / `cardRadius` / `imageRadius`

The single per-block "Paragraph / Image radius" field coupled three different
concepts (prose radius, card radius, image radius). It has been replaced by up
to three dedicated fields — each block only declares the ones that have a real
effect on its rendering:

| Block | Radius fields |
|---|---|
| Text | `paragraphRadius` |
| Text + Images | `paragraphRadius`, `imageRadius` |
| Gallery | `imageRadius`, `paragraphRadius` (wide carousel overlay) |
| CTA | `paragraphRadius`, `imageRadius` (accessories) |
| Location | `paragraphRadius`, `cardRadius` (address card), `imageRadius` (map) |
| Form | `imageRadius` (split widgets) |
| Key figures / Linked pages / Testimonial / Document | `cardRadius` |
| Article list / carousel / featured | `cardRadius` |

`blockRadius` ("Block radius") now also defaults to **"Theme default"** and
follows the theme `cardRadius` (a block is a large card-like surface). Like
before, it only applies in `exterior` lateral mode and from the `sm:`
breakpoint up; leaving it empty makes it track the theme via
`iw-radius--card`. Existing blocks that relied on its old `rounded-none`
default now inherit the theme card radius — re-select `rounded-none` per block
to opt out.

### Theme-following defaults

The new fields default to **"Theme default"** (empty value): the element then
follows the matching value from **Settings > Themes > Default settings > Spacing and radius** through the
compiled `iw-radius--paragraph` / `iw-radius--card` / `iw-radius--image`
utility classes. Changing the theme borders config updates every
non-overridden block — no content edit needed. Editors can still override any
field per block.

### Existing content (breaking)

The legacy `paragraphImageRadius` value stored in 2.x pages is **ignored** —
no automatic data migration is shipped. After upgrading, all blocks fall back
to the theme borders defaults. If a block needs a different radius than the
theme, re-select it in the new dedicated field(s).

### Theme borders config

- `borders_radius` ("Default radius") is renamed **`borders_cardRadius`**
  ("Card radius"). The legacy stored value is read transparently and rewritten
  on the next theme save — nothing to do.
- New field **`borders_paragraphRadius`** ("Paragraph radius"), default
  `rounded-none`.
- `borders_imageRadius` is unchanged.

### CSS variables

| 2.x | 3.0.0 |
|---|---|
| `--border-radius` | `--border-cardRadius` (deprecated alias `--border-radius` kept for buttons / forms / menus during the 3.x cycle) |
| — | `--border-paragraphRadius` (new) |
| `--border-imageRadius` | unchanged (falls back to `--border-cardRadius`) |

If your custom CSS reads `--border-radius`, switch to `--border-cardRadius`;
the alias will be removed in a future major.

### Radius picker (admin)

The `iw_theme_radius_selector` field type is now a compact dropdown (one line
when closed) with a miniature corner preview per option. In block forms it
shows a "Theme default" first option; in the theme borders form it keeps the
explicit `default_value` behavior. Custom XML using this type:

```xml
<!-- Block form: theme-following default -->
<property name="cardRadius" type="iw_theme_radius_selector" colspan="6">
    <meta><title>iw_sulu_tailwind_theme.card_radius</title></meta>
    <params>
        <param name="theme_key" value="cardRadius"/>
    </params>
</property>
```

A component setting of the theme forms that can stay empty follows another
setting of the same theme instead. `inherit_fields` lists the fields to read,
in order, from the theme being edited, and `inherit_value` covers the case
where they are all empty. The list mirrors the stylesheet fallback, so the
preview shows the radius the site renders:

```xml
<!-- Theme form: empty follows the card radius, as var(--border-radius) does -->
<property name="components_sidebarRadius" type="iw_theme_radius_selector" colspan="6">
    <meta><title>iw_sulu_tailwind_theme.components_label_radius</title></meta>
    <params>
        <param name="inherit_fields" value="borders_cardRadius,borders_radius"/>
        <param name="inherit_value" value="rounded-none"/>
    </params>
</property>
```

Without one of these params, an empty field previews "none" while storing
nothing: picking "none" saves nothing and the fallback keeps rounding the
component. `RadiusSelectorEmptyValueContractTest` rejects such a field in the
theme forms.

### Twig

Custom templates embedding `_block_wrapper.html.twig` must pass
`paragraphRadius` instead of `paragraphImageRadius`. Two new functions help
when building custom blocks — see [Twig reference](twig-reference.md):

- `iw_sulu_tailwind_theme_radius_class(context, blockValue)` — class to emit
  (block override or `iw-radius--*` theme utility)
- `iw_sulu_tailwind_theme_effective_radius(context, blockValue)` — resolved
  Tailwind class for structural decisions

## Article hero image & author avatar → single selection

The article **hero image** (`heroImage`, `article-hero.xml`) and the custom
**author avatar** (`avatar`, `article-authors.xml`) move from
`media_selection` to `single_media_selection`. Both now store a single scalar
media id instead of a `{ids: […]}` collection.

### Existing content (breaking)

No data migration is provided. After upgrading, articles that had a hero image
or a custom author avatar selected with the 2.x multi-selection will show the
field empty — **re-select the image in the admin** (Article > Hero, and the
custom author's avatar). The initials fallback keeps rendering for authors
without an avatar.

### Twig

Resolution is simplified accordingly — the `is iterable` / `|first` legacy
handling is gone. Custom templates reading these fields should resolve the id
directly:

```twig
{# before #}
{% set id = content.heroImage is iterable ? content.heroImage|first : content.heroImage %}
{# after #}
{% set media = sulu_resolve_media(content.heroImage, app.request.locale) %}
```

Article listings (cards, featured) resolve their image the same way, from an
already-resolved media object. Their excerpt image follows the same single
selection as the rest of Sulu 3, see [The excerpt image is read at
all](#the-excerpt-image-is-read-at-all-fixed-breaking-for-overrides).

## Unified image pipeline (`<picture>` avif/webp + focus point)

Every content image now renders through a single partial,
`blocks/common/_image.html.twig`, which emits a `<picture>` with progressive
`avif`/`webp` sources, a fallback `<img>`, and the media **focus point** applied
automatically. Blocks, galleries, article cards/heroes, avatars and the mega
menu were migrated to it. See [`twig-reference.md`](twig-reference.md#partial-blockscommon_imagehtmltwig)
for the full parameter list and [`css-api/images.md`](css-api/images.md) for the
CSS surface.

### Template overrides (breaking)

If you override any bundle template that renders an image, the markup changed
from a bare `<img src="{{ media.thumbnails[...] }}">` to a partial include.
Re-base your override on the new structure:

```twig
{# before #}
<img src="{{ media.thumbnails['iw_theme_16_9']|default(media.url) }}" alt="…" loading="lazy" class="w-full object-cover" style="aspect-ratio: 16/9">

{# after #}
{{ include('@ItechWorldSuluTailwindTheme/blocks/common/_image.html.twig', {
    media: media,
    format: 'iw_theme_16_9',
    ratio: '16/9',
}) }}
```

Inline `style="aspect-ratio: …"` is gone everywhere: ratios are now enumerated
CSS classes (`.iw-ratio--16-9`, `--4-3`, `--1-1`, `--3-4`, `--9-16`, `--21-9`,
…). Add a new `.iw-ratio--X-Y` rule if you need a ratio outside the shipped set.

### New CSS classes

Static, hand-written in `app.css` (no Tailwind safelist needed):

- `focus-img-X-Y` (object-position) and `focus-bg-X-Y` (background-position),
  `X`/`Y` ∈ `{0,1,2}` — applied from the media focus point.
- `.iw-ratio--X-Y` — aspect-ratio boxes.
- `.iw-parallax` / `.iw-parallax--{subtle,medium,strong,extreme}` — wide-carousel
  parallax headroom.

### AVIF toggle

The avif `<source>` is emitted unconditionally by Sulu (it always exposes the
`.avif` thumbnail key). A new theme setting **Default settings → Images → “Serve images
as AVIF”** (`imageAvif`, default **on**) lets you disable it on a server whose
imagine driver (GD/Imagick) cannot encode AVIF — otherwise the browser would
pick an avif source that fails to load. WebP and the original stay served.
Imagick is recommended in production; GD works when built with WebP + AVIF.

### Dead image formats fixed

Templates referenced `iw_hero_lg` / `iw_hero_md`, which were **never defined** —
they silently fell back to the full-size original. They now use the defined
`iw_theme_16_9` / `iw_theme_hero` formats (properly sized + focus-aware). If your
theme defined these format keys, the previous behavior is preserved; otherwise
hero images are now correctly downscaled.

`iw_og_image` — referenced by the SEO templates (`_opengraph`, `_twitter_card`,
`_jsonld_article`, `_jsonld_event`) for `og:image` / `twitter:image` / JSON-LD —
had the same latent issue: it was never defined, so social crawlers received the
full-size original (or a 400×400 fallback). It is now defined as **1200×630
`outbound`** (the 1.91:1 ratio recommended by Open Graph and Twitter
`summary_large_image`). When this thumbnail is served, `_opengraph` also emits
`og:image:width` / `og:image:height` so Facebook/LinkedIn render the preview
immediately at the right ratio. Existing media generate the new thumbnail on next
access (or run `sulu:media:regenerate` to prebuild them).

### Article hero crop (breaking, visual)

For the focus point to actually crop the hero, `.iw-article-hero` variants now
have a **definite height** via `aspect-ratio: var(--iw-article-hero-ratio, 16/9)`
(capped by `--iw-article-hero-max-height`). Previously the image was shown at its
natural height and clipped by `overflow`, so `object-fit: cover` / the focus
point had no effect. Consequence: on wide viewports heroes now crop around the
**focus point** (or the **center** when none is set) instead of showing the
**top** of the image. Override `--iw-article-hero-ratio` (e.g. `21 / 9`) per theme
for a more panoramic hero.

### Article blocks follow the card ratio (breaking, visual)

The `article_list` (grid, cards) and `article_carousel` blocks used to crop
every image to 16:9 whatever the theme said, which cut A4 posters down to a
strip. They now read the card ratio of **Blocks > Cards** (see
[Block cards get a tab of their own](#block-cards-get-a-tab-of-their-own-breaking-admin-visual)), and each block can
pick its own under **Settings > Image ratio**. On a theme whose card ratio is
16:9 nothing changes. On any other, published blocks take the theme's ratio
after the upgrade, a portrait one with one more column. The `list` style keeps
its 4:3 unless the block picks a ratio.

Article listing pages gain the same choice per page, along with the listing
style, and a project can add its own ratios with an `iw_ratio_*` image format.
See [Ratios an editor can pick](css-api/images.md#ratios-an-editor-can-pick).

## Page hero banner + overriding H1 (new)

Page templates gain an optional **Hero** section (`page-hero.xml` fragment) with
the per-page content: `heroImage` renders a full-width, focus-aware banner at the
top of the page (reusing the unified `<picture>` pipeline), `heroTitle` — when
set — becomes the page **H1**, overriding the page title (keep a short page name
for menus/breadcrumb and a longer editorial headline on the page), and
`heroSubtitle` adds a tagline.

The banner **appearance** is configured site-wide in the theme admin
(**Components → Page hero**) and applies to every page: height
(`sm`/`md`/`lg`/`full`), optional parallax, title placement (over / below /
hidden) with free horizontal + vertical positioning, a readability veil, and
breadcrumb placement (with the title / top bar / hidden). These are exposed to
Twig as `iw_sulu_tailwind_theme.pageHero_*`.

New public CSS API `.iw-page-hero*`, overridable via `--iw-page-hero-*`. See
[page-templates.md](page-templates.md#page-hero-optional-banner).

### The banner no longer depends on the image (breaking, visual)

The image used to be the **condition** for the hero: without one, the component
was never called and every appearance setting — height, alignment, title
placement, breadcrumb mode — was silently ignored. Wanting a tall header with a
centered title and no photo was simply impossible.

The image is now a **property** of the hero. The component renders in both
cases, so a page without a banner gets the same layout settings as one with a
banner. Three consequences to check after upgrading:

- **Pages without a banner image now show a header box** the height of
  `pageHero_height` (`md` → up to 560 px by default). Set the height to `sm`, or
  restyle `.iw-page-hero--no-image`, if that is too much for your site.
- **`pageHero_breadcrumb` is now honored without an image too.** The breadcrumb
  used to be forced into a top bar; with the default `with_title` it now sits
  inside the header.
- **`.iw-page-title` is gone.** The image-less headline is rendered by the hero
  component like any other, as `.iw-page-hero__title` inside
  `.iw-page-hero--no-image`. Custom CSS targeting `.iw-page-title` or
  `--iw-page-title-*` must move to those.

Without an image the header sits on a transparent background and takes the theme
text colors (no white-on-photo treatment, no text shadow). `--iw-page-hero-bg`
paints a flat color behind it. `pageHero_shade` and `pageHero_parallax` are
ignored — there is nothing to veil, and nothing to scroll — and `below` falls
back to `overlay`, there being no image for the header to sit under.

### Every page now carries an H1 (breaking, visual)

A page with no banner image and no `heroTitle` — the most common case of all —
used to render **no `<h1>` at all**: the fallback to the page title was computed
but only used on the banner branch. Silent, and costly for SEO and screen
readers.

The heading is now always emitted, falling back to the page title, which means
**pages that previously showed no headline now show one**. If a template of
yours already renders its own headline inside the content blocks, you will get
two — remove one, or set **Components → Page hero → Title display** to
`hidden`: the H1 is then kept in the markup but visually hidden through the new
`.iw-visually-hidden` utility, so the document stays correct without the visible
duplicate. With that setting and no image, no empty banner is rendered either.

The same applies with a banner: `hidden` no longer drops the `<h1>` from the
page, it only hides it visually. A `heroImage` whose media was deleted no longer
drops the whole header: it falls back to the image-less banner.

**New Stimulus controller** `hero_parallax` — register it in your
`controllers.json` (see the README) to enable the parallax option; without it
the banner still works, just without the scroll effect. If you use a **custom
page template**, include the fragment via XInclude and add the `_page_hero`
include to your Twig to opt in.

---

## Articles share the page head (breaking, content)

Pages and articles now take their head from one fragment, `hero-content.xml`:
`heroImage`, `heroTitle` and `heroSubtitle`. Articles gain the **displayed
title** pages already had, which replaces the H1 and takes words put forward
and coloured. The `<title>` tag, Open Graph, the structured data, listings and
cards keep the article title.

### The article tagline is renamed (breaking)

The article `subtitle` is now `heroSubtitle`. Sulu only resolves the fields a
template declares, so an article not migrated yet **shows no tagline**, and
saving it in the admin **drops the former one for good**. Run the migration on
every environment as soon as the bundle is updated, before anyone edits an
article:

```bash
php bin/console iw-sulu:theme:migrate-article-hero --dry-run
php bin/console iw-sulu:theme:migrate-article-hero
```

It moves draft, live and historical rows in every locale, can run twice, and
clears the HTTP cache. A project whose own article templates include
`article-hero.xml` names them with `--template=app_press_release` (the
bundle's three are migrated by default).

Smart content selections of articles keep exposing the tagline as `subtitle`,
now read from `heroSubtitle`: a card template reading `article.subtitle` is
unchanged. A template reading `content.subtitle` on an article page reads
`content.heroSubtitle` instead.

### Article image crops (fixed)

The article image offered `iw_hero_lg` and `iw_hero_md` in the crop tool, two
formats the bundle never declared, so a crop made there was never drawn. It
now offers `iw_theme_hero` and `iw_theme_16_9`, the formats the article styles
display. Crop the hero again in those formats where a framing matters.

### Fragments

`page-hero.xml` and `article-hero.xml` are kept and include `hero-content.xml`,
so a project template including them keeps working and gains the new fields.
The page field labels become neutral ("Main image", "Displayed title",
"Subtitle"), the same on pages and articles.

## Image credits and AI label (new)

The **Credits** of the media library now show on the images, laid over a
corner by default, and an image declared as made or modified with AI carries
the European Union "AI" icon with a translated label (AI Act, article 50).
See [Credits and AI label](css-api/images.md#credits-and-ai-label).

- **Schema**: the origin of the images lives in a table of the bundle,
  `iw_sulu_tailwind_theme_media_origin`. Create it with
  `php bin/adminconsole doctrine:schema:update --force` (or your
  migrations). Until then, images render without a label, never an error.
- **Visual**: a credited image gains its credit, every image with credits on
  the site at once. **Default settings > Images > Image credits**
  set to *Do not show* brings the former rendering back.
- **Markup**: a credited or AI image is wrapped in a `span.iw-media` that
  takes the classes of its `<picture>`, the `<picture>` turning `contents`.
  CSS written against `picture.some-class` for such an image targets
  `.iw-media.some-class` instead. An image with nothing to say is unchanged.
- **Template overrides**: a raw `_image` call (the caller sizes the image)
  passes `notice: 'parent'` or `notice: 'wrap'` to carry the notices, see
  [Where they show](css-api/images.md#where-they-show). The mega menu
  featured column no longer puts `mb-4` on its image: the space under it is
  compiled CSS, on the image or on its wrapper. A lightbox link of your own
  includes `components/_lightbox_description.html.twig` for its caption.
- **Lightbox**: its caption now shows the AI label and the credit, and the
  media description next to the title. **Show image names** becomes **Show
  image names and descriptions** (same field). Timeline steps, the image
  widgets of accordions and forms, and cards that are no link open their
  image in the lightbox too: the image widget used to link to the bare file
  outside a text and images block.
- **Structured data**: the `image` of articles and events becomes an
  `ImageObject` with `creditText` and `copyrightNotice` when the media is
  credited.
- **Editors**: declare the origin of AI images in the media form, under
  **License**. Images uploaded before stay *Photo or human-made* until
  someone says otherwise.
- **Admin**: the image settings gather in a new **Default settings > Images**
  tab, as they apply to every image and not to blocks only: **Serve images as
  AVIF** and the **Consent** picture (formerly under Blocks), the credits and
  the corner, and the **Default share image** (formerly under Details). The
  values keep their keys: nothing to migrate.

## New content blocks: accordion, iframe, code (new)

Three block types are added to `iw_theme_default` and to the article templates.
They are additions, not breaking changes: existing content is unaffected, and no
migration is required.

### `accordion` — collapsible items / FAQ

Built on native `<details>`/`<summary>`, so keyboard operation, the expanded
state announced to screen readers, and the whole open/close behaviour work
**without JavaScript** — including "one item open at a time", which uses the
native shared `name` attribute rather than a script.

Two consequences when overriding it: there is **no state class** (target
`details[open]`), and **`aria-expanded` must not be added** — the browser already
derives it from the open state, and writing it by hand desynchronises.

Styles: `list` (default), `cards`, `bordered`. Optional schema.org `FAQPage`
markup, whose answers keep only the plain HTML schema.org accepts (headings,
paragraphs, lists, emphasis): a link of the answer keeps its text in the markup
and stays a link on the page. Each panel gets an id, so a single answer can be
linked to directly.

**New Stimulus controller** `accordion`, **optional**: it only backfills the
exclusive grouping on browsers predating Chrome 120 / Safari 17.2 / Firefox 130,
and opens the panel targeted by the URL fragment.

### `iframe` — external embed

URLs are validated server-side (`https` only, no credentials, optional
`blocks.iframe.allowed_hosts` allowlist); an invalid URL renders nothing. No
sandbox mode grants `allow-top-navigation`, so an embed can never redirect the
page hosting it. Camera, microphone and geolocation are opt-in per block.

Sizing: aspect ratio, preset height, or a free height emitted through a `<style>`
block scoped to the embed id (clamped server-side — no inline `style` attribute).

Styles: `default`, `fullwidth`.

### `code` — pasted HTML/JS widget

Runs **sandboxed by default** (`srcdoc` + `sandbox="allow-scripts"`, opaque
origin): scripts execute, but cannot reach the page DOM, cookies, storage or the
admin session. The theme stylesheet is linked into the sandbox and the frame
reports its height, so the widget looks and sizes like native content.

Unsandboxed execution is a **project-level opt-in**
(`blocks.code.allow_unsandboxed: true`); until then the checkbox does not exist
in the admin form. Content can never widen what configuration allows, so setting
it back to `false` returns every existing block to the sandbox with no migration.

Read [code-block-security.md](code-block-security.md) before enabling it.

Styles: `default`, `fullwidth`.

### Third-party consent (transverse)

The iframe and code blocks can gate loading behind consent. When they do, the
frame carries **no `src` and no `srcdoc`** until allowed — no request, no cookie,
no IP disclosed. Any cookie manager drives it through a neutral
`window.iwConsent` API; adapters for Axeptio, Tarteaucitron, Klaro, Cookiebot and
Didomi are in [consent.md](consent.md).

**How** an embed gets consent is one project setting, `consent.mode`
(`placeholder` by default, `delegated`, `none`), overridable per webspace. The
blocks no longer choose it: the iframe and code blocks lost their *Consent
before loading* select for a **Load without waiting for consent** checkbox,
unchecked by default. A block saved with the old select now waits for consent
the way the site is configured, whatever value it stored. Tick the box on the
embeds that set no tracker.

The YouTube and Vimeo videos of the widget zone go through the same mechanism
and **always wait for consent**, with no field to skip it. Until now a video
only waited when it had a preview image, and a video without one called the
platform on page load. The service keys are `youtube` and `vimeo`. The preview
image stays optional and dresses the placeholder. A hosted video file is not
affected.

**New Stimulus controllers**: `consent` — register it with **`"fetch": "eager"`**,
unlike every other controller in the bundle, because it installs the API your
cookie manager calls; and `embed_resize` (lazy) for self-sizing code embeds.

---

## Navbar chrome: rule, shadow, blur, translucency (new)

The bar used to offer only its colors and a binary transparent/solid choice. It
now has a **Bar chrome** section (Menu tab): bottom rule (width + free color),
drop shadow, background opacity and backdrop blur — see
[menus.md](menus.md#bar-chrome). Plus a transparent-mode logo variant per
breakpoint, cross-faded on the same state as the background.

### The scroll shadow is now a setting (breaking, visual)

The `menu` Stimulus controller used to add Tailwind's `shadow-md` to the bar past
10px of scroll — an unconfigurable shadow, absent at rest. It no longer does:
the shadow is `--iw-menu-shadow`, driven by **Bar chrome > Drop shadow**, applied
at rest as well as on scroll.

**Themes upgraded without touching that setting therefore lose their scroll
shadow.** Pick *Subtle* to get the closest equivalent — it now shows at the top
of the page too, which is the intended behavior. `transition-shadow` was dropped
from the menu templates at the same time; the transition lives in the compiled
CSS.

### The frame of the bar no longer inherits the background

It used to repaint the bar background, which was invisible with an opaque color
but would double a translucent one. The frame around the bar (`<nav>` then,
`.iw-menu__frame` since the menu structure change below) is now transparent,
the header spans the full width and already paints it.

The **sidebar** menu is the exception: there the sticky element *is* the frame,
so its header carries a new `.iw-menu--sidebar` class that moves the chrome onto
`.iw-menu--sidebar > .iw-menu__frame`. If you override a sidebar menu template,
keep the class on the `<header>`.

### Logo markup moved to a partial

The four medias are resolved once in
`@ItechWorldSuluTailwindTheme/menu/_logo_images.html.twig`, included by every
menu template. If you override a menu template and copied the old inline
resolution, switch to the include — otherwise the transparent-mode variants never
render. Pass `transparentSwap: false` inside overlays and side panels: they paint
their own opaque background, so the pale variant would show over the wrong
surface.

---

## Mega menu: snippet links fixed, parent pages reachable (fixed, visual)

In snippet mode, every link of the mega menu pointed to `#` under Sulu 3: the
template read `link.url`, a Sulu 2 shape. Links are now read with
[`iw_sulu_tailwind_theme_link()`](twig-reference.md#iw_sulu_tailwind_theme_linkcontent-view-forcenewtab),
which takes the URL from the snippet content and the target from its view.
What changes on screen:

- **Unresolved links disappear.** An item whose page was deleted or
  unpublished is no longer rendered, instead of pointing to `#`. An image
  card stays, without its link.
- **The dropdown's own link is rendered.** A Mega Dropdown with its `link`
  filled now shows it, with its title, at the top of the panel and of the
  mobile accordion.
- **Native mode can reach parent pages.** The **Parent page access** checkbox
  of the navbar now also applies to the native mega menu. A theme where it was
  already checked shows the link at once.
- **Menu buttons get the menu size.** The global CTA and the featured column
  CTA use `.iw-menu__button`: their style is kept, their size no longer
  follows the page buttons. See [Menu buttons](menus.md#menu-buttons).
- **Card and featured images are decorative** (`alt=""`), their title is
  right beside them.

If you override `_megamenu.html.twig`, read every `link` field through the
function: `link.url` is always null under Sulu 3.

---

## Menus: keyboard, focus and ARIA (breaking for template overrides)

The `menu` Stimulus controller was rewritten around two ARIA patterns,
disclosure for what drops down and dialog for the panels the burger opens. See
[Accessibility](menus.md#accessibility). On screen, the menus look the same.
What changes for the visitor: Escape closes, the focus is managed, level 3 of
the navbar opens without a mouse, a click no longer closes a dropdown hover
just opened, and opening a panel no longer shifts the page.

**If you override a menu template**, the old controller API is gone:

| Removed | Now |
|---------|-----|
| `menu#toggleDropdown`, `menu#toggleMobileSubmenu`, `menu#toggleMegaDropdown` | `menu#toggleDisclosure` on a button with `aria-expanded="false"` and `aria-controls="<id>"` |
| targets `dropdown`, `dropdownParent`, `subdropdown`, `subdropdownParent`, `submenu`, `megaParent`, `megaDropdown` | `popupTrigger` on the button of a floating dropdown; the content is found by its id |
| targets `curtainLeft`, `curtainRight` | classes `iw-menu__curtain iw-menu__curtain--left` / `--right` |
| values `animation`, `slideDirection` | classes on the panel: `iw-menu__dialog iw-menu__dialog--{none\|fade\|slide\|curtain}` and `--from-{top\|right\|bottom\|left}` |
| `invisible opacity-0` on the panel, translate utilities on the sidebar | `iw-menu__dialog`, `iw-menu__sidebar--{left\|right}`, opened by `--open` |
| `data-menu-panel-id-param` on a drill-down row | `aria-controls` pointing to the sub-panel id |

The panels also need `role="dialog"` and an `aria-label`, and the burger
`aria-controls`. The sidebar panel is now a `<div>`, not an `<aside>`: it is
not complementary content, and `dialog` is not an allowed role on `<aside>`. In the mega menu, each panel now sits right after its button,
inside a `.iw-mega-menu__item` wrapper, and the `<nav>` became full width with
the container inside it. A `MenuAccessibilityContractTest` in the bundle lists
every rule a template must follow.

The chevrons of the menus now go through `components/_nav_arrow.html.twig`:
they follow the theme's chevron setting like every other chevron of the site.
With no chevron set, they look as before.


## Menu bar height becomes a setting (breaking, visual)

The bar height was written in the templates (`h-16 md:h-20`, `h-16` for the
burger) while the logo height was a setting going up to 200px, so a tall logo
stuck out of the bar and covered the first link of the panels. The **Bar**
group of the Menu tab now sets it, and the bar grows to hold the logo. See
[Bar height](menus.md#bar-height). What changes on screen:

- **The burger bar is 80px on desktop**, like the other types. It used to stay
  at 64px.
- **Dropdowns hang from the bar**, not from their button: the navbar level 2
  and the language dropdown now start at the bottom edge of the bar.
- **A tall logo grows the bar** instead of overflowing it.
- **Logos reach the height set.** The `iw_theme_logo_desktop` and
  `iw_theme_logo_mobile` image formats capped a raster logo at 80 and 64px
  whatever the setting. They now go up to 400px. Clear the format cache so
  existing logos are regenerated:
  `bin/adminconsole sulu:media:format:cache:clear`.

If you override a menu template, replace `h-16`, `md:h-20`, `top-16` and
`pt-16` with the classes of the [reference](menus.md#css-classes-reference):
`.iw-menu__bar`, `.iw-menu__below-bar`, `.iw-menu__bar-spacer`,
`.iw-menu__overlay-nav--below-bar`, `.iw-menu__bar-dropdown`.

---

## Menus: lists, landmarks and current page (breaking for template overrides)

A screen reader user now gets the structure a sighted visitor sees. See
[Structure and current page](menus.md#structure-and-current-page). On screen,
the menus look the same, except for the page being displayed:

- **The current page is marked.** Its link is underlined and colored, the
  entries leading to it are colored. The color is the new **Current page text**
  setting of the menu colors (`--iw-menu-text-active`). Unset, each level uses
  its hover color.
- **Skip link.** The bundle `base.html.twig` starts with a "Skip to content"
  link, and `<main>` became `<main id="main-content" tabindex="-1">`. A project
  base template adds both, see
  [Custom integration](custom-integration.md#7-skip-link-and-main-landmark).

**If you override a menu template or target its markup in CSS:**

| Before | Now |
|--------|-----|
| The bar wrapped in a `<nav>` (`.iw-menu > nav`, `.iw-menu--sidebar > nav`) | A `<div class="iw-menu__frame">`. Only the lists of links are a `<nav aria-label="Main menu">` |
| Menu entries as sibling `<a>`, `<button>` and `<div>` | `<ul class="iw-menu__list">` and `<li>` at every level, language switcher and social links included |
| The panel named "Main menu" | The panel is named "Menu", the `<nav>` inside it "Main menu" |
| A `<nav>` per drill-down level | One `<nav>` around every level (`.iw-menu__panels`), a `<div class="iw-menu__panel-body">` per level |
| Social links inlined in each template, the name as an `aria-label` on the icon `<span>`, the icon as an inline `style` | `components/_social_links.html.twig`: the name inside the link, the icon `aria-hidden`, the icon URLs in a `<style>` block |
| The logo link built in each template, unnamed with the logo alone | `menu/_logo_link.html.twig`, named "Home page of {site name}" when the name is hidden |
| Mobile accordions copied in the navbar, burger and mega menu | `menu/_nav_accordion.html.twig` |

The mobile accordion of the **native mega menu** used to differ from the navbar
one: its level 2 had no `iw-menu__dropdown--level-2` background and its level 3
always repeated the parent link. It now shares the accordion of the other
types, so it takes the level 2 background and repeats the parent link only
when **Parent page access** is checked.

The controller keeps the bar usable through `.iw-menu__frame`, so a template
without it leaves the logo and the burger inert while the panel is open.
`MenuStructureRenderTest` in the bundle renders every type and checks these
rules.

---

## Transparent menu bar: only over a hero (breaking, visual)

The **Transparent navbar** setting made the bar transparent on every page,
while nothing slid under it: the content started below the bar, which then
showed the page background. With the usual white text, the links, the logo
and the burger vanished on a white page. See
[Transparent bar over a hero](menus.md#transparent-bar-over-a-hero). What
changes on screen:

- **The bar is transparent only over a hero image that opens the page**, and
  the hero now slides under it, up to the top of the window. On any other
  page the bar stays opaque.
- **The hero grows by the height of the bar**, so its picture and text keep
  the room they had. A full-screen hero stays one screen tall.
- **Background on scroll is on by default.** A theme saved without the
  setting now gets its background back on scroll. Uncheck it to keep the old
  behavior.
- **The blur is dropped too** while the bar is transparent, and the regular
  bar comes back while a panel is open.
- **New colors** for the bar over a hero, in the *Transparent bar, over a
  hero* group of the menu colors. Empty, the regular colors apply.
- **All five types** follow the setting. The documentation used to say
  navbar and mega menu only, while the burger, fullscreen and sidebar already
  applied it.
- **The sidebar** now honours *Background on scroll*: its bar never took the
  background back.

**If you override a hero template**, add `data-iw-menu-overlay` to its outer
element when it opens the page with an image, and pad its content with
`--iw-menu-overlap`. The bundle heroes take a `menuOverlay` parameter for it.
`HeroMenuOverlayRenderTest` and `MenuTransparentBarTest` in the bundle guard
these rules.

---

## Navbar and mega menu: the burger width becomes a setting (breaking, visual)

The links gave way to the burger at 768px, written in the templates. With five
or six entries, a long label or social icons, the bar overflowed the screen
between 768 and 1100px. **Switch to the mobile menu** in the Menu tab now sets
that width: automatic, 768px, 1024px or 1280px. See
[Links or burger](menus.md#links-or-burger). What changes on screen:

- **The default is Automatic.** The links show from 768px wherever they fit
  on one line, the burger takes over where they do not. A site whose links
  overflowed between 768 and 1100px now shows the burger there. Pick 768px to
  keep the old behavior.
- **First-level labels stay on one line.** They wrapped on up to three lines.
- **Long dropdowns scroll** instead of running off a short screen, except a
  level 2 that opens a level 3 beside it.
- **Mega menu grids of 4 and 5 columns keep 3 columns** between 768 and
  1024px, instead of 2.

**If you override `_navbar.html.twig` or `_megamenu.html.twig`**, replace the
`hidden md:block`, `hidden md:flex` and `md:hidden` of the bar with
`iw-menu__desktop-only` and `iw-menu__mobile-only`, and put
`iw-menu--collapse-{{ collapseAt }}` on the header. Otherwise the template keeps
switching at 768px whatever the setting says.

---

## Fullscreen menu: layout of the panel (superseded)

This rework of the fullscreen panel is superseded within 3.0.0: the
`fullscreen` type is now a burger full screen, see
[The fullscreen menu becomes a burger with a picture](#the-fullscreen-menu-becomes-a-burger-with-a-picture-breaking-visual).
The `iw_theme_menu_curtain` image format it brought stays, for the picture of
the burger panel. Clear the format cache after the update:
`bin/adminconsole sulu:media:format:cache:clear`.

---

## Menus: finishing (visual)

- **Social icons share one height** and keep the ratio of their file, in the
  menu and the footer. A raster icon is served through the `iw_theme_icon`
  format instead of the square `50x50` thumbnail, which cropped a wide logo.
  An icon with no color set now takes the text color: it vanished.
- **An empty menu color is no longer written** to the stylesheet. It was
  written as an empty variable, which beat every fallback.
- **Dropdown radius** and **Round the top corners too** settings. A dropdown
  hanging from the bar now has square top corners by default.
- **A chevron of its own for the menu**, with one color per level and an
  optional rotation. The menu templates draw `_nav_arrow.html.twig` with the
  new `role: 'menu'`.
- **Dividers of the mobile accordion and the drill-down panels** moved from the
  entries to their `<li>`, and the entries got some inner room (given back by a
  negative margin): the focus ring is drawn inside the entry, off the text,
  without running into the divider above. If you override those templates,
  keep `iw-menu__divider border-b` on the `<li>`.
- **The inline language switcher** lines up with the links above it, and the
  current language is written with the second-level text color on its
  second-level background (it took the panel text color, white on white with
  a light second level).
- **Sidebar sub-lists** take the level backgrounds like the other accordions:
  their text already took the level colors, and could vanish on the sidebar
  background.
- **Language switcher before or after the social icons** in the bar, a new
  setting.
- **The pictogram points** setting turns a menu chevron drawn facing another
  way than right back before use.
- **Third level text hover** is now offered in Menu > Colors (the variable
  existed, the field did not). A level with no hover color of its own takes
  the one of the level above: the second and third levels used to fall back
  to their own text color, so hovering them changed nothing.
- **Colors per level, everywhere**: a text takes the colors of the level whose
  background it sits on. Drill-down sub-panels of level 3 take the level 3
  background and text (they took level 2), and their header takes the colors of
  its sub-panel (it took level 1). The fullscreen panel writes all its levels in
  the level 1 text, since they all sit on its background. In the mega menu, the
  links of the panel take the level 2 text, the featured column the level 3
  text, and the mobile accordion of the snippet mode paints its level 2
  background. See [Menu Colors](menus.md#menu-colors).

---

## The sidebar menu becomes a burger on a side (breaking for template overrides)

The `sidebar` and `burger` types opened the same navigation in a dialog, only
the size of the dialog set them apart. They are now one type, `burger`, with a
**Panel** setting: `Full screen` (the former burger) or `On a side` (the former
sidebar), plus **Side** and **Panel width**.

**Nothing to do for a stored theme.** A menu saved as `sidebar` is read as a
burger on a side, with its width, its side and a sliding panel
(`MenuConfigNormalizer`, applied by `ThemeConfig::getMenuConfig()`), and is
written in the new shape on its next save. An export made before the change
imports the same way.

What changes on screen:

- **The bar of a side panel stays at the top** of the window while scrolling
  (the sidebar bar scrolled away), and follows **Hide on scroll down**, which
  the sidebar ignored.
- **A left panel moves the burger to the start of the bar**, next to the panel
  it closes (the close button sat more than 800px away on a desktop).
- **The side panel starts under the bar**, and so does the backdrop: the bar is
  no longer dimmed.
- **The accordion of the side panel is the one of the burger** (dividers, focus
  ring, colors per level). The sidebar had its own copy, with smaller rows.
- **Social icons**: in the bar from 768px, and at the foot of the panel. The
  sidebar showed them in the bar only, on every width.
- **The rows of the full-screen panel stop at a readable width**,
  `--iw-menu-panel-content-width` (default `40rem`), instead of running along
  the whole screen. Where they sit is a setting, see below.

Renamed or removed:

| Before | After |
|--------|-------|
| `menu/_sidebar.html.twig` | `menu/_burger.html.twig` with `panelLayout: 'side'` |
| `sidebarWidth`, `sidebarPosition` | `panelWidth`, `panelSide` (new `panelLayout`) |
| `--iw-menu-sidebar-width` | `--iw-menu-panel-width` |
| `.iw-menu--sidebar`, `.iw-menu__sidebar--{left\|right\|open}` | `.iw-menu__overlay--side` + `--{left\|right}`, opened by `.iw-menu__dialog--open` |
| `.iw-menu__bar-spacer` | Removed, the side panel starts under the bar |
| `menu#toggleSidebar`, targets `sidebar` / `sidebarBurger` | `menu#toggle`, targets `panel` / `burger` |
| `context: 'sidebar'` of `_nav_panels.html.twig` | Removed, the dialog sets `--iw-menu-panels-offset` |

**The bar chrome moved onto `.iw-menu::before`** (all menu types): background,
bottom rule, shadow and blur are painted by that layer, between the panels and
the content of the bar. A panel sliding in from the top used to pass over the
background of the bar, behind its logo only. A project that restyled the chrome
on `.iw-menu` targets `.iw-menu::before` instead. Over a hero, a transparent bar
takes its background at once when a panel opens, no longer through the scroll
fade.

The inline padding of the panels is now one variable, `--iw-menu-panel-gutter`
(`1.5rem`, `2rem` from 640px), read by the accordion, the drill-down panels and
their sub-panel headers. The `px-6 sm:px-8` utilities are gone from those
templates.

---

## Menus: a fourth level (new, breaking for template overrides)

**Child levels** goes up to 4, with its own colors (background, text, hover,
chevron: `--iw-menu-fourth-*`, each falling back on level 3), always offered in
Menu > Colors. See [Four levels](menus.md#four-levels).

The accordion and the navbar dropdowns are now rendered by recursive macros
instead of one block per level. Their markup for levels 1 to 3 is unchanged
(pinned by `MenuLevelsSnapshotTest`), except:

- **Navbar**: a level 3 dropdown that opens a level 4 beside it no longer
  scrolls, like a level 2 opening a level 3.

If you override `_nav_accordion.html.twig` or `_navbar.html.twig`, port your
changes to the level macros: a block copied
per level will not render the fourth one.

---

## The fullscreen menu becomes a burger with a picture (breaking, visual)

The `fullscreen` type had its own panel and its own navigation: two curtains
with the picture, large titles, two columns, folds. It is now the burger full
screen, which gains what the fullscreen had to offer and keeps its accordion or
drill-down panels:

- **Picture** beside the links, on the side opposite the burger, from **Picture
  from** up (768, 1024 or 1280px). The links zone is exactly **Panel width**
  (the same field as the side panel, 480px by default here), the picture takes
  the rest.
  It is fetched only when the panel opens, and never below that width.
- **Side** now places the burger in full screen too: on the left, the burger
  opens the bar and the picture goes to the right.
- **Position of the links**: automatic, against the picture, centered or
  against the edge. Automatic puts them against the picture, and centers them
  without one (they were lined up with the logo).
- **First level size**: normal or large.

**Nothing to do for a stored theme.** A menu saved as `fullscreen` is read as a
burger full screen (`MenuConfigNormalizer`): its picture carried over, a large
first level, centered links if it was centered and against the bar otherwise,
a panel sliding in from the right. The next save writes it in the new shape.

Gone with the type: **Two columns**, **Text alignment** and **Folding
sub-menus**. The links take the accordion of the burger, every level folding.

| Before | After |
|--------|-------|
| `menu/_fullscreen.html.twig` | `menu/_burger.html.twig`, full screen |
| `fullscreenImage` | `panelImage` (new `panelImageFrom`, and `panelWidth` for the links zone) |
| `fullscreenAlign` | `panelContentPosition` (`auto`, `image`, `center`, `bar`) |
| `twoColumns`, `fullscreenCollapse` | Removed |
| `.iw-menu__fullscreen-*`, `.iw-menu__curtain`, `.iw-menu__dialog--curtain` | `.iw-menu__overlay--image*`, `.iw-menu__panel-media`, `.iw-menu__panel-main` |
| `--iw-menu-fullscreen-l1-size`, `--iw-menu-fullscreen-indent`, `--iw-menu-fullscreen-rule` | `--iw-menu-panel-l1-size` |
| `--iw-menu-panel-gutter` computed on the container of the bar (full screen) | `--iw-menu-panel-edge`, with `--iw-menu-panel-pad-start` / `--iw-menu-panel-pad-end` placing the links |

---

## Burger: the language switcher no longer shows twice (breaking, visual)

**Switcher placement** set to its default, formerly *bar and open menu*, showed
the switcher in the bar and in the open menu at once: on a phone, with the
menu open, the same choice sat twice on the screen. The default now splits by
width, *bar on a wide screen, open menu on a phone*, at the width of **Menu >
Display > Move into the open menu** (1024px by default). A site that wants the
switcher in the bar on a phone too picks *bar only*.

Below 768px, the dropdown of the bar also shows the short code of the language
whatever the label format, a full name taking room a phone's bar does not have.

---

## Button and pictogram fields (new)

Two field types hold a whole button, or a pictogram, in one property named
freely: `iw_theme_button` (link, button style, pictogram, pictogram alone) and
`iw_theme_icon_picker` (library or media, outline or solid, size, placement). A
level can carry several of them, where the fixed names of the old fragments
collided silently. Render a button with `iw_sulu_tailwind_theme_button()` and
`components/_button.html.twig`, see
[Button and pictogram fields](button-field.md).

The admin JS gains `sulu-media-bundle` as a peer dependency: rebuild the admin
after the update.

### Buttons and pictograms move onto their fields (breaking, migration provided)

Every button and pictogram of the bundle now uses them:

| Where | Before | After |
|---|---|---|
| `ctaButtons` of every block (`cta-buttons.xml`), cards and timeline steps included | `link`, `style`, `iconCustom`, `icon`, `iconMedia`, `iconSize`, `iconPosition`, `iconGap` on each item | one `button` (`iw_theme_button`) on each item |
| Card | `iconCustom`, `icon`, `iconMedia`, `iconSize` | one `icon` (`iw_theme_icon_picker`) |
| Clickable card | `link` (link) + `linkStyle` | one `link` (`iw_theme_button`) |
| Key figure, timeline step | `iconCustom`, `icon`, `iconMedia`, `iconSize` | one `icon` (`iw_theme_icon_picker`) |
| Mega menu, featured column and call to action | `cta_title`, `cta_link`, `cta_style` | one `cta` (`iw_theme_button`), the old text becoming the title attribute of the link |

Sulu only resolves the properties a template declares, so content stored the
old way renders its blocks without their buttons, its cards and figures without
their pictograms. **Run the migration once, on every environment holding
content:**

```bash
php bin/console iw-sulu:theme:migrate-buttons --dry-run
php bin/console iw-sulu:theme:migrate-buttons
php bin/console cache:pool:clear cache.app
```

It covers pages, snippets and articles, draft and live, on MySQL and
PostgreSQL. It can be run twice: a value already moved is left alone. It also
moves the oldest pictograms, a bare media stored under `icon` (cards, steps) or
`image` (key figures), so `iw-sulu:theme:migrate-icons` is no longer needed.
`iw:tailwind-theme:check` reports any content row still in the old shape.

The migration moves a style as it finds it, it does not rename it. Content
written against the style names of an older theme (`primary`, `secondary`,
`accent`) keeps them, and on a theme naming its buttons otherwise the class
matches no rule: the button shows the generic look of `app.css` instead of the
theme's colours. `iw:tailwind-theme:check` lists these buttons, one line per
content, site and style, drafts included. Pick one of the theme's styles in
the admin, the check does not guess which one was meant.

Only the blocks of the bundle are touched, recognised by their type. A project
block that includes the old fragments keeps its content as it is.

**Changes a template override has to follow:**

- `blocks/common/_cta_buttons.html.twig` reads `cta.button` and draws each
  button with `components/_button.html.twig`.
- `blocks/common/_icon.html.twig` takes `icon:` (a resolved picker) where the
  blocks passed `item:`.
- A clickable card draws its button through the same partial with `tag: 'span'`,
  and its anchor now carries the target and rel of the link.
- The mega menu reads `cta` through `iw_sulu_tailwind_theme_button()`. A button
  whose link has no title attribute is labelled with the title of the linked
  page, where it used to need its own text.
- The gap of a pictogram is a class (`.iw-button--icon-gap-<n>`), no longer an
  inline `style`.

**Deprecated:** the `icon-picker.xml` and `icon-placement.xml` fragments, and
the `item:` shape of `_icon.html.twig`. They stay for project templates and go
in the next major version.

---

## CTA banner: the title alignment setting now applies (breaking, visual)

The `--banner` style hardcoded `text-center` and never read `titleAlignment`, so
the **Title alignment** field was offered in the admin and did nothing. It now
drives the whole content column: heading, subtitle, body column inset and the
actions row. The `--centered` and `--split` styles were already correct and are
untouched.

**Existing banners will move.** The field defaults to `left` in `cta.xml`, so
every banner saved so far carries `left` in its content — not because an editor
picked it, but because the setting had no visible effect to pick against.
Reopen those blocks and set **Title alignment** to *Center* to keep the previous
rendering.

Left untouched on purpose: the default stays `left` at the XML level, since it
is the right default for `--centered` and `--split`. The banner template falls
back to `center` when the value is absent, so a block that predates the field
keeps its centered hero.

---

## Related articles section removed (breaking)

The fixed "Related articles" section at the bottom of blog posts is gone, along
with its sidebar counterpart in the `sidebar` blog style. Article bodies now
accept every base block type, so listing articles is the job of the
`article_list`, `article_carousel` and `article_featured` blocks — which offer
what the fixed section never did: margins, spacing, variants, layout styles and
a properly scoped smart content.

Removed:

- the `relatedArticles` field (fragment `article-related.xml`) from
  `iw_blog_post`;
- the **Articles > Show related articles** and **Related articles count**
  theme settings (`articles_showRelated`, `articles_relatedCount`), and the
  matching `showRelated` / `relatedCount` keys of
  `iw_sulu_tailwind_theme_article_config()`;
- the `article_related` Twig block, `articles/common/_article_related.html.twig`
  and every `.iw-article-related*` class and `--iw-article-related-*` variable.

**Migration.** Content stored under `relatedArticles` stays in the database but
is no longer read or rendered. Where a "read next" section is wanted, add an
`article_list` (or carousel / featured) block at the end of the article body and
scope its smart content. Templates overriding `{% block article_related %}` must
drop the override — the block no longer exists.

Two behaviors worth knowing, both fixed by the move: the section had no margin
setting of its own, and a smart content left unfiltered listed the current
article among its own related ones. Blocks have per-instance margins and are
scoped explicitly, so neither carries over.

## Heading sizes compile to `clamp()` (breaking, visual)

Heading sizes set in the theme admin were emitted verbatim, at every viewport: an
`h1` at `6rem` stayed 96px on a phone, overflowed the screen and dragged the
whole page into horizontal scrolling. `ThemeCompiler` now emits a fluid size for
`--font-size-h1` … `--font-size-h6`:

```css
/* h1 configured at 6rem */
--font-size-h1: clamp(3.4rem, 2.533rem + 4.333vw, 6rem);
```

The configured size is the **maximum**, reached from `1280px` up — large screens
render exactly what was set. Below that it scales down to `2rem + (size - 2rem) × 0.35`
at `320px`, so only what exceeds `2rem` is compressed. A size at or below `2rem`
is emitted literally: a restrained typographic scale compiles to exactly the CSS
it did before. Body and link sizes are never made fluid — `--font-size-base` is
the reference every `rem` is measured against.

Headings also gained `overflow-wrap: break-word`, so a single long word cannot
overflow at any size.

**Migration.** Nothing to change; recompile the themes
(`php bin/console iw-sulu:theme:compile`) so the stylesheets pick up the new values. What
changes visually is small screens, where large headings shrink. To keep a literal
size on one level, redefine the variable after the theme stylesheet:

```css
:root { --font-size-h1: 6rem; }
```

## Forms confirm their submission (new)

A successful submission used to hand the visitor an empty form and no message at
all — SuluFormBundle redirects to `?send=true` and stores a per-locale success
text, but exposes neither to Twig. The form block now renders that text in place
of the form, in a `.iw-form-success` box, falling back to a translated default
(`iw_sulu_tailwind_theme.form_success_default`) when the admin field is empty.

Sulu's redirect is completed with the id of the submitted form and an anchor
(`?send=true&iw_form=12#iw-form-12`), so a page with two form blocks only
confirms the one that was posted, and the visitor lands on the confirmation.

**Migration.** Nothing to change, unless the project overrides
`forms/_sulu_form.html.twig`: such an override renders the form unconditionally
and therefore keeps the old silent behaviour. Add the branch — see
[Form block](form-block.md#after-a-successful-submission).

## Variant colors are edited in one field (changed)

The variant form no longer lists a color picker per color. All of them are
edited through `iw_theme_variant_editor`, which paints a mock block and
recolors the element you click. Clicking a part opens the settings that part
owns, all together: a border color with its width, a link with its hover, the
seven form colors. Settings with no resting state of their own sit with the
element they belong to, so clicking is enough to reach all of them.

**No data migration.** The stored shape is untouched: the mapper folds the
colors for the form and spreads them back for the entity. Every existing theme
opens and saves unchanged, which was verified by round-tripping the eight test
themes and diffing the stored tokens.

This only matters if you override the variant form XML: the sibling color
properties are gone, replaced by a single `colors` property.

Color pickers also gained a clear button, so a color can be unset once picked
rather than only overwritten. It is hidden in the palette editor, where a base
role with no color would compile to a grey palette.

## Variant surfaces (new)

A block variant now describes **surfaces** on top of its individual colors. A
surface is a background, the color of the text on it, and its border, which is
what makes an element put forward legible without hand-tuning every color.

Four surfaces: block, content, paragraph and accent. The block and paragraph
backgrounds already existed and simply joined theirs. New in this release:

- a **content** background and border, painted on `.iw-block__content`, which
  covers everything the block holds, title included. It has no text color of
  its own: the title, subtitle and paragraph colors of the variant already
  cover its text and are more specific
- an **accent** surface, published for whatever puts an element forward and
  applied by no block on its own
- a **border** on every surface, with a width of 1px, 2px or 3px

**Nothing changes for an existing theme.** Every new field starts empty, and an
empty value emits no declaration at all, so a variant that sets none of them
renders exactly as before. There is no data migration.

One structural change is worth knowing about if you override templates:
`_block_wrapper.html.twig` now **always** opens its inner container, named
`iw-block__content`. It used to appear only when it carried the interior
container or the max-width cap. Selectors written against the old markup that
assumed the block content was a direct child of the `<section>` need updating,
though nothing in the bundle did so.

`--iw-variant-highlight` is unchanged and keeps its role: a highlighted word on
a normal background. It is not a surface, and using it as a background is what
these surfaces exist to replace.

See [`css-api/block-variants.md`](./css-api/block-variants.md) for the full list
of custom properties.

## Title colours are honoured in blocks too (fixed)

`iw_sulu_tailwind_theme_title_markup()` no longer takes a second argument. It
used to accept a flag, false in every block template, that turned a marker
naming a colour back into a plain highlight.

That made `title_editor.blocks.color` a setting with no effect: turning it on
offered the palette button, the editor picked a colour, the marker was stored -
and the page still rendered the theme accent.

A marker now renders what it says, wherever the title sits. Only the config
decides which buttons an editor is offered.

**This changes existing pages** whose block titles already carry a coloured
marker: they were rendering as the variant highlight and will now show the
colour that was chosen. Nothing else moves.

If you override a template that calls the function with two arguments, drop the
second one - Twig fails on the extra argument, and only on the page carrying
that title.

## Multi-line titles with highlighted words (new)

Titles can now span several lines and put a few words forward in another color.
Editors select words and press a button; the value stays plain text.

### Field type change (breaking for custom templates)

Block titles, page hero titles and the article subtitle move from `text_line`
to `iw_theme_title_editor`:

| Property | Where | Context declared |
|----------|-------|------------------|
| `title`, `subTitle` | the 13 blocks that have a block heading | `blocks` |
| `heroTitle`, `heroSubtitle` | `fragments/page-hero.xml` | `pages` |
| `subtitle` | `fragments/article-hero.xml` | `pages` |

Which buttons each context offers is a project setting, see
[Title editor](./title-editor.md#configuring-which-buttons-appear). The defaults
are the highlight button on block headings and the palette button on page
titles.

**Existing content needs no migration**: a title without a marker is already
valid input, and the renderer leaves it untouched apart from escaping it,
exactly as Twig did before.

Two properties deliberately keep `text_line`, because neither is a heading:

- the page `title` and the article title, which feed the URL (`sulu.rlp.part`),
  the menus and the breadcrumb
- the `title` / `subTitle` of a **key figure**, which are the caption of a
  number and render as `<span>`, not as a heading

If you wrote your own page or block template, switch the type and add the
params you want. See [Title editor](./title-editor.md).

### Template overrides (breaking)

If you override a template that prints a title, the raw variable no longer
renders the markers. Replace:

```twig
{# before #}
<h2 class="iw-block__title">{{ title }}</h2>

{# after: false = an explicit color degrades to the variant highlight #}
<h2 class="iw-block__title">{{ iw_sulu_tailwind_theme_title_markup(title, false) }}</h2>
```

`iw_sulu_tailwind_theme_title_markup()` is declared `is_safe: html`, so no
`|raw` is needed - and none should be added.

Anywhere the title must be **plain** (a `<title>` tag, a meta description, an
`alt`, an aria-label, a `data-*` attribute), use
`iw_sulu_tailwind_theme_title_text()` instead. Note that `|striptags` is NOT
enough: it removes tags, and a marker is not a tag.

### New variant token: `highlight`

Block variants gain a **Highlight color**, compiled to `--iw-variant-highlight`
and consumed by the `.iw-highlight` class. A variant that leaves it empty falls
back to `--color-accent`, so nothing has to be configured for the feature to
work. The shipped theme presets set it on all their variants.

### New CSS classes

| Class | Color source |
|-------|--------------|
| `.iw-highlight` | `--iw-variant-highlight`, falling back to `--color-accent` |
| `.iw-text--{color}` | the named palette color |
| `.iw-text--{color}-{shade}` | the named palette color at that shade |

The `.iw-text--*` set is generated from the palette, one class per color and per
shade, under both the role alias and the slug. It adds roughly 9 KB to the
compiled CSS, under 1 KB once compressed.

---

## Borders tab becomes Defaults, with a site-wide block gap (breaking, admin)

The **Borders** tab of a theme is renamed **Defaults**: it now hosts every
site-wide default that is not tied to a single component (components already
have their own tab). The border radii keep their own section inside it, with the
same field names and the same storage - no data migration.

What changes for an integration:

| 2.x / earlier 3.0 dev | 3.0.0 |
|---|---|
| Form key `iw_theme_config_borders` | `iw_theme_config_defaults` |
| Admin route `/admin/themes/:id/borders` | `/admin/themes/:id/defaults` |
| View `iw_sulu_tailwind_theme.edit_form.borders` | `iw_sulu_tailwind_theme.edit_form.defaults` |
| Translation key `iw_sulu_tailwind_theme.borders` | `iw_sulu_tailwind_theme.defaults` |

Only bookmarks and code that referenced the form key or the view name are
affected. Themes stored in the database are untouched: the radii still live in
`tokens.borders`, and the new settings live in `tokens.defaults`.

### New setting: gap between the two zones of a split block

**Defaults > Blocks > Gap between zones** (`defaults.blockGap`, default
`1.5rem`) drives the space between the two content zones of every split block:
text + images, form + widget, map + info, CTA + accessory. It compiles to
`--iw-blocks-gap` and is applied through the new `.iw-split-gap` utility, which
halves the value below the `md` breakpoint so a spacious desktop gap does not
turn into a hole once the zones are stacked.

This replaces the hardcoded per-template values, so some blocks shift visually
on upgrade with the default setting:

| Block / layout | Before | After (default `1.5rem`) |
|---|---|---|
| Text + images (classic, mosaic, sidebar) | `0.5rem`, `1.25rem` from `md` | `0.75rem`, `1.5rem` from `md` |
| CTA `--split` | `0.5rem`, `1.25rem` from `md` | `0.75rem`, `1.5rem` from `md` |
| Form `--split` | `2rem` | `0.75rem`, `1.5rem` from `md` |
| Location `--map-with-info` | `2rem` | `0.75rem`, `1.5rem` from `md` |
| Location `--fullwidth` | `1.5rem` margin below the map | `0.75rem`, `1.5rem` from `md` |
| Text + images `--fullwidth` | `0.75rem` of content padding, and an explicit `0` was ignored | the gap **plus** the content padding, the side facing the image now honouring `0` |
| Text + images `--split-screen` | halves edge to edge, the spacing came from the text padding | a gutter between the halves, the padding adding to it |

Set the theme to **Spacious (32 px)** to keep the previous spacing of the form
and location blocks, and to **None** to get the edge-to-edge `--split-screen`
back. Per-block variables (`--iw-block-text-images-gap`,
`--iw-block-cta-split-gap`, `--iw-block-form-split-gap`,
`--iw-block-location-map-with-info-gap`, `--iw-block-location-fullwidth-gap`)
override the token for a single block - see
[`css-api/transverse.md#split-block-gap`](./css-api/transverse.md#split-block-gap).

### New setting: gap between a block's titles and its content

**Defaults > Blocks > Gap between titles and content** (`defaults.titleGap`,
default `1.5rem`) drives the space below the titles group of every block that
renders it through `blocks/common/_titles.html.twig` - 57 templates. It compiles
to `--iw-blocks-title-gap` and is consumed by the new `.iw-block__titles`
wrapper.

That space used to be the separator's own `my-6`, which means a block variant
configured with `separatorMode: none` had **no** spacing at all between its
titles and its content. It now keeps the theme's gap whether the separator is
shown or not - a visible fix on those variants.

Two form styles carried their own margin on top of that and no longer do:

| Style | Before | After |
|---|---|---|
| Form `--centered` | `2rem` (`mt-8`) below the titles | the theme title gap |
| Form `--card` | `1.5rem` (`mt-6`) inside the card, below nothing, adding to its `p-8` | removed, the card's own padding stands alone |

Two styles render their title without the partial and stay untouched: the
gallery in `--wide-carousel` and the location block in `--overlay`. Both paint
the title onto a medium - inside the cartouche over the slides, and on the
header of the floating card over the map - where a rule under the heading reads
as noise and the "image" separator mode has nowhere to land.

`text` in `--quote` used to be on that list and no longer is: it renders a
heading above a quote like any other block, so it goes through the partial and
gains the separator, the variant separator mode and this gap. Its subtitle is
unaffected, it remains the attribution printed under the quote.
`BlockTitleSeparatorContractTest` now holds the rule and the two exemptions.

### Fixed: the image widget ignored the block's image radius

**Image radius** reached the image widget and stopped there. It was handed to
the slider, which owns no radius on purpose and expects the calling template to
wrap and clip it - and the widget wrapped nothing. The video and the map widgets
each had their wrapper, so the setting worked on every kind except images, on
`text_images` and both form blocks alike.

The images now sit in `.iw-widget__image-wrap`, which carries the class and
clips to it, for a single image as for a carousel. `WidgetContractTest` now
fails any widget handed a radius that puts it nowhere.

### Pictograms move onto the shared picker (breaking, migration provided)

A key figure carried its pictogram in a media field named `image`. That name is
now the shared one, where `icon` holds a library name and `iconMedia` holds a
media, so a media stored the old way renders nothing at all.

**Run the migration once, on every environment holding content:**

```bash
php bin/console iw-sulu:theme:migrate-icons --dry-run
php bin/console iw-sulu:theme:migrate-icons
php bin/console cache:pool:clear cache.app
```

It moves each stored media to `iconMedia` and turns `iconCustom` on, so the
block keeps showing the editor's own file. It can be run twice - a pictogram
already moved is left alone.

**Pages, snippets and articles are all covered**, since the block can be placed
on any of them. The command reads `pa_page_dimension_contents`,
`sn_snippet_dimension_contents` and `ar_article_dimension_contents`, skipping
the last one when SuluArticleBundle is not installed, and reports what it moved
table by table. MySQL and PostgreSQL are both supported.

Cards and timeline steps carry a pictogram too, and through the same shared
picker, but both blocks appear in this version: nothing of theirs needs moving,
and the migration leaves them alone.

This command is superseded by `iw-sulu:theme:migrate-buttons`, which moves these
pictograms straight onto the `iw_theme_icon_picker` field. See
[Buttons and pictograms move onto their fields](#buttons-and-pictograms-move-onto-their-fields-breaking-migration-provided).

In exchange, key figures gain what the buttons have: the theme library, a size,
and a spacing.

**One rendering changes.** A media SVG used to be shown as it is, and still is
everywhere except on buttons, where it is masked and takes the colour of the
label. A library icon on a card, a step or a figure takes the variant's
highlight colour, the one already colouring the marked words of a title.

### New theme setting: the marker pictogram

**Components > Maps** gains an icon picker beside the marker colour and the
marker media. A media still wins over it. The map controller reads the SVG from
a `<template>` rather than an attribute.

### New: an icon library, and pictograms on buttons

The theme now ships [Heroicons](https://heroicons.com/) 2.2.0 under MIT, 324
icons in two weights, offered through Sulu's own icon overlay with search. No
configuration is needed: the bundle registers the sets itself.

Buttons are the first to use it. A call-to-action can carry a pictogram, taken
from that library or from the media library, placed left or right of the label,
with its own size and spacing. Nothing changes on existing buttons - the fields
are empty and no icon is printed.

The icons paint themselves with `currentColor`, so one icon reads correctly on
every button style without a colour setting. A media icon follows the same rule
when it is an SVG; a bitmap is shown as it is, since masking a logo would turn
it into a silhouette.

Two site-wide settings come with it under **Buttons > Global button settings**,
the icon size and the icon / text spacing, each with a per-button override. Render an icon anywhere with
`iw_sulu_tailwind_theme_icon()`, see
[`twig-reference.md`](./css-api/../twig-reference.md).

### New accordion style: split

The accordion gains a fourth style, **Split**: the questions in one column of
the shared split grid, a widget in the other - a text, a picture, a video or a
map, the same catalogue the form block offers. It comes with the settings that
go with two zones (which side the questions take, the width share, the vertical
alignment, the media radius) and writes no CSS of its own, the two-zone layout
being shared with `text_images`, `form` and `location`.

A pure addition: no existing block changes.

### New widget: the accordion

The accordion also becomes a **widget**, offered by `text_images` and both form
blocks: questions beside a text, beside a form, beside a picture. It reuses the
accordion's own items partial, so the native `<details>` markup, the icons and
the surfaces are the block's rather than a copy. Three settings - the questions,
the icon, whether one answer closes the others - and the defaults for the rest.

The accordion block does not offer it, its split zone already sitting beside an
accordion.

### New block field: highlight the figures (key figures)

The counter of a key figure took the paragraph colour while the label under it
took the title colour, so the number - the point of the block - read quieter
than its own caption. The cards block had no such problem: `.iw-card__number`
has always used the variant's highlight colour.

**Settings > Highlight the figures** (`highlightNumbers`) closes that gap, and
it is **on by default**, blocks already published included. The colour is the
variant's existing *highlight colour* (Colours > Highlight colour), the one
already driving the `[[marked]]` words of a title, so there is no new colour to
pick and one setting governs all three.

The `--progress` style is left out: its percentage accompanies a bar rather
than leading the block, and would compete with the colour of the bar itself.

**What this means for an existing site**: key figures blocks change colour on
deploy, from the paragraph colour to the highlight colour of their variant.
Untick the setting per block to get the previous look back, or repoint
`--iw-key-figure-counter-highlight-color` for something else entirely.

### New block field: image scrim, and the text over an image follows the variant

Three `text_images` styles lay the text over the image and darken it so the text
stays readable: `--hero-banner`, `--overlay`, and `--classic` once its image
becomes a background. That veil was fixed at 60% black, owned by the bundle.

It is now **Settings > Images > Image scrim** (`imageScrim`), with four steps -
*None*, *Light*, *Medium*, *Strong* - and *Medium* reproduces the previous 60%
exactly, so nothing moves until an editor changes it. The `--overlay` gradient
keeps its four stops proportional to the chosen strength.

Two of those styles also forced their text to white through a `text-white`
utility on the content wrapper. That forcing stopped working a while ago: a
variant declares its colours on `.iw-variant--N h1…h6`, `.iw-variant--N
.iw-block__subtitle` and `.iw-variant--N p`, which all outrank a `color`
inherited from an ancestor. The result was a block where the title and the text
followed the variant while anything the variant did not name stayed white.

The dead forcing is gone, and so is the `prose-invert` class the three templates
carried, which was never defined anywhere: this bundle deliberately does not
ship `@tailwindcss/typography`.

`--hero-banner` and `--overlay` also painted their veil whether or not the block
carried an image, greying the block over nothing and dragging the text down with
it. They now paint it only over an image, the way `--classic` always has.

Two other places tried to pin a text colour and lost the same cascade fight, and
they keep the forcing because there the block paints the background itself: the
title and subtitle in the `--wide-carousel` cartouche (gallery), which came out
in the variant's heading colour over black, and the floating card of the
location block in `--overlay`, whose rule claimed to override the variant and
tied with it. Both now win, and both expose their colour as a token -
`--iw-block-gallery-overlay-title-color`, `--iw-block-gallery-overlay-subtitle-color`
and the existing `--iw-block-location-card-color`. The rule of thumb: whoever
guarantees the background guarantees what reads on it, which is exactly the
contract `.iw-surface--accent` already had.

**What this means for an existing site**: the text of these three styles follows
the block variant, like every other block. If yours look washed out, either pick
a variant whose text contrasts with the veil, or lower the scrim. Blocks already
in place keep the veil they had, unless they never had an image to veil.

### New block field: image spacing (mosaic, gallery grid & masonry)

Three image grids gain a per-block **Image spacing** field, left on *Theme
default* out of the box: `text_images` in `--mosaic` (`mosaicGap`) and the
gallery in `--grid` and `--masonry` (`galleryGap`). The stored value is the
class name (`iw-gap--4`), consistent with the `rounded-*` and `mt-*` values
stored by the other pickers.

On the mosaic, the default also changes: its images used to sit `0.5rem` apart
(`1.25rem` from `md`) and now follow the site-wide image gap, `1.5rem` by
default. Pick **Very compact** on the block, or lower the theme's image gap, to
get the previous rhythm back.

On the gallery, an explicit choice now wins over the seamless layout deduced
from a lateral padding of 0 - that deduction is unchanged when the field stays
on *Theme default*.

### Grid spacing splits into three settings (breaking)

**Components > Cards > Card spacing** (`cardGap`, `--iw-cards-gap`) used to
drive the spacing of every grid in the theme, cards or not. It now covers the
article card grids only - the ones the Cards section actually styles - and two
new settings take the rest, both under **Defaults > Blocks**:

| Grid | Was | Now |
|---|---|---|
| Article list (cards / grid / list), article carousel, article featured | `cardGap` | `cardGap`, unchanged |
| Text + images mosaic, gallery grid / masonry / slider | `cardGap` | **Gap between images** (`defaults.imageGap`, `--iw-blocks-image-gap`) |
| Accordion, documents, linked pages, testimonials, key figures | `cardGap` | **Gap between components** (`defaults.componentGap`, `--iw-blocks-component-gap`) |

Both new settings default to `1.5rem`, which is also the old fallback, so a
theme that never touched the card spacing renders identically. A theme that
**did** set it now has to set the two new ones to the same value to keep every
grid aligned - that is the breaking part.

Custom CSS reading `--iw-cards-gap` to restyle a non-article grid must switch
to the matching token; the per-block variables are unchanged.

---

## The CTA block is gone, every block carries its own buttons (breaking)

A call to action was a block type: to put two buttons under a text, an editor
added a second block and repeated the title, the text and the settings. Buttons
are now a property of the blocks themselves.

**`config/templates/fragments/cta-buttons.xml`** holds the whole thing: a Sulu
block listing the buttons (no fixed number of slots any more), an alignment
select that follows the block title by default, and a layout select for side by
side or stacked. Sixteen block templates include it - everything except `form`
and `separator`:

```xml
<xi:include href="../fragments/cta-buttons.xml"
            xpointer="xmlns(sulu=http://schemas.sulu.io/template/template) xpointer(/sulu:properties/sulu:property|/sulu:properties/sulu:block)"/>
```

The buttons render at the end of the block through `_block_wrapper`, or under
the text column in a two-zone layout (text + images, map + info, text + key
figures), where the CTA belongs to the copy that leads to it. See
[`css-api/transverse.md#block-actions-cta`](./css-api/transverse.md#block-actions-cta).

### What replaces each CTA style

| CTA style | Replacement |
|---|---|
| `--banner` | `text_images` in `--hero-banner` or `--overlay`, plus its buttons |
| `--centered` | `text` in `--one-column`, plus its buttons |
| `--split` + image accessory | `text_images` in `--classic` |
| `--split` + location accessory | `location` in `--map-with-info` |
| `--split` + video accessory | `text_images` in `--classic` with the new **Video** media type |
| `--split` + counter accessory | `key_figures` in the new `--split` style |

### Existing content is not migrated (breaking)

A page holding a CTA block keeps the data in its blocks list, but the type no
longer exists, and Sulu's block resolver reacts to that before this bundle ever
sees the block:

| Environment | What happens |
|---|---|
| `dev` (and the admin preview) | `UnexpectedValueException: Metadata type "cta" in "blocks" not found` - the page fails to render |
| `prod` | the error is logged, then the block falls back to the container's `default-type`, `text`: the title and the rich text still render, the buttons and the accessory are lost |

There is no migration command: **rebuild those blocks before deploying 3.0.0**,
using the table above. Find them first - a CTA block is stored as
`"type": "cta"` in the `blocks` property of the content, so one query per
content table lists everything still holding one:

```sql
SELECT id, locale, stage FROM pa_page_dimension_contents
WHERE JSON_SEARCH(templateData, 'one', 'cta', NULL, '$.blocks[*].type') IS NOT NULL;

SELECT id, locale, stage FROM ar_article_dimension_contents
WHERE JSON_SEARCH(templateData, 'one', 'cta', NULL, '$.blocks[*].type') IS NOT NULL;

SELECT id, locale, stage FROM sn_snippet_dimension_contents
WHERE JSON_SEARCH(templateData, 'one', 'cta', NULL, '$.blocks[*].type') IS NOT NULL;
```

Both stages matter: fixing only the `live` rows leaves the block in the `draft`,
where it resurfaces the day the page is published again. Edit the draft and
republish.

### Two blocks gained what the CTA accessories did

`text_images` in `--classic` gets a **Media type** field: *Images* (unchanged)
or *Video*, with a YouTube id, a Vimeo id or a hosted file plus its poster. The
media zone then renders the player instead of the image slider. A **Playlist**
toggle on YouTube swaps the video id for a playlist id, the part after `list=`
in its link, and embeds the playlist. YouTube only plays a public or unlisted
one.

`key_figures` gets titles, a subtitle and a rich text - it was the only block
without them - and a `--split` style putting that text beside the figures. The
existing styles render the new title group above their figures, so a block that
leaves those fields empty is unchanged.

### CSS

`.iw-block-cta*` is gone in full. The button row is now
`.iw-block__actions` with `--row` / `--column`, `--align-*` and `--flush`
modifiers, and `.iw-block__action` on each button; `--iw-block-cta-actions-gap`
and `--iw-block-cta-actions-margin-top` become `--iw-block-actions-gap` and
`--iw-block-actions-margin-top`.

## Accordion cards follow the variant

The `--cards` style of the accordion drew its own hairline border and took the
site-wide card colour, while the eight other cards of the bundle had moved to
the **paragraph surface of the variant**. Two blocks under one variant looked
like two designs, and no amount of variant configuration closed the gap.

The accordion now follows the same rule as the rest:

```css
/* before */
background-color: var(--iw-accordion-card-surface, var(--iw-article-card-surface, transparent));
border: var(--iw-accordion-rule-width, 1px) solid var(--iw-accordion-rule-color, …);

/* after */
background-color: var(--iw-accordion-card-bg, var(--iw-variant-card-bg, transparent));
border: var(--iw-variant-card-border-width, 0) solid var(--iw-variant-card-border, transparent);
```

**What changes on a site:** accordion cards take the colour of the variant
instead of the admin card colour, and they lose their border unless the variant
asks for one. That border was never requested by anyone - it is the same
correction the other cards received.

**To keep the old look:**

```css
.iw-block-accordion--cards .iw-accordion__item {
    --iw-accordion-card-bg: var(--iw-article-card-surface, transparent);
}
```

and set a border width on the variant itself, which frames every card of the
page consistently rather than the accordion alone.

**Renamed:** `--iw-accordion-card-surface` → `--iw-accordion-card-bg`.

The `--list` and `--bordered` layouts take that same surface on the box they
draw, where they previously had none. The three layouts now fill identically,
which is what lets a variant colour an accordion without knowing which one an
editor picked. To keep a bare accordion:

```css
.iw-block-accordion--list,
.iw-block-accordion--bordered {
    --iw-accordion-surface-bg: transparent;
}
```

Accordions are filled **by default**: the new Fill setting starts on the
paragraph surface, since that is what a variant defining one expects
everywhere else. Set it to *No fill* for an accordion that sits straight on the
page, which is how they rendered before.

`--list` also gained the corner radius the two other layouts already had, and
the `overflow: hidden` that makes it clip. It never had one: with no fill of
its own the square corners went unnoticed, and they showed the moment a row got
a background.

The row hover and the focus ring now read `--iw-variant-link-hover` and
`--iw-variant-link-color`, falling back to the theme primary as before. A
variant that sets no link colour is unaffected.


## The text widget takes the paragraph surface

The rich text a two-zone block puts in its second zone rendered on nothing at
all: `iw-widget__text` carried no surface, where every other rich text of the
bundle carries `iw-block__text` and gets the paragraph surface of the variant
with it. A theme with a paragraph background and light text left that one panel
unreadable, and it was the last place in the bundle where that could happen.

It now carries both classes - `iw-block__text` for the surface,
`iw-widget__text` kept as the hook a project may already target.

**What changes on a site:** a text widget under a variant with a paragraph
background gains that background, its padding and its radius, matching the text
zone beside it. Under a variant without one, nothing changes.


## The form's info panel takes the paragraph surface

In `form --split`, the panel beside the form took the **block** background -
the colour of the very thing it sits inside - with white text over it. On any
variant where block and panel agreed it dissolved into the block, and no
variant setting could pull it apart. Meanwhile `form --card`, one rule below,
already took the paragraph surface like every other card of the bundle.

The panel now takes that same surface, border included, and its title,
subtitle and text follow the variant instead of a hard-coded white.

**What changes on a site:** the info panel switches from the block colour to
the paragraph surface of the variant, and its text from white to the variant's
colours. To keep the old look:

```css
.iw-block-form--split .iw-block-form__info {
    --iw-block-form-info-bg: var(--iw-variant-block-bg, var(--color-primary));
    --iw-block-form-info-color: #fff;
}
```

A rich text widget inside that panel no longer paints the surface a second
time: the panel carries it, so the widget would have drawn a smaller rectangle
of the same colour floating in the middle of it.

## A block can drop the background or the border of its variant (new)

Only one half of one surface could be switched off from a block: **Couleur de
fond**, which dropped the block background and nothing else. The block border,
and both halves of the content surface, were whatever the variant said. A site
that wanted one block without the thin outline its variant draws had to
duplicate the variant, which is how a palette of four colours turns into eight
entries that must be kept in step by hand.

**Settings > Backgrounds and borders** now holds four checkboxes, all on by
default:

| Checkbox | Property | What it drops |
|---|---|---|
| Fond du bloc | `showBackground` | The block background (unchanged, renamed) |
| Bordure du bloc | `showBlockBorder` | The block border |
| Fond du contenu | `showContentBackground` | The content surface background |
| Bordure du contenu | `showContentBorder` | The content surface border |

The old label said "Couleur de fond" without saying which of the four surfaces
it meant. It now says "Fond du bloc", and the three new ones follow the wording
already used by the variant editor.

The block `text` gained the group with the others. It was the only block with a
block radius and no background switch, so its surface was painted whether the
editor wanted it or not.

The block `separator` gained it too. It used to declare a background toggler of
its own and nothing else, so a variant with a border drew an outline around
every separator that no editor could remove. The toggler is now the **Fond du
bloc** checkbox of the group. The property is still `showBackground`, so
published separators keep their answer.

**Migration.** Nothing to change in your content: published pages carry none of
these keys and every one of them reads as on when absent, so a site renders
exactly as before until an editor unticks a box. Recompile the themes
(`php bin/console iw-sulu:theme:compile`), since the block border and the
content surface now hang off attributes the previous stylesheets do not know:
without it the new checkboxes do nothing.

**Custom blocks.** A block that builds its own `<section>` instead of extending
`blocks/common/_block_wrapper.html.twig` must carry `data-has-bg`,
`data-has-border` on the section and `data-content-bg`, `data-content-border` on
its `.iw-block__content`, or the surfaces they gate stop painting on it. A
contract test checks the blocks of the bundle, not yours.

**Turning both content switches off also removes the padding of that surface.**
It has none of its own, only a theme token, so the only question it can answer
is whether the surface exists at all. The padding of the block itself never
follows: the editor sets it field by field, and a block with no fill keeps its
spacing.

## The page banner follows the heading scale (breaking, visual)

The title of a page banner sized itself, behind a variable nothing ever wrote:

```css
.iw-page-hero__title { font-size: var(--iw-page-hero-title-size, clamp(1.75rem, 4vw, 3rem)); }
```

`--iw-page-hero-title-size` is not emitted by the compiler and has no admin
field, so the hard-coded range was always the answer. The banner was the only
title of the bundle that ignored the typographic scale, and it ignored it in
both directions: capped at 3rem however large the h1 of the theme, and pinned at
1.75rem on a phone however small.

That is visible on any theme with a display scale. One theme in production sets
h1 at 4.8rem and h2 at 4rem: its banner stopped at 3rem, so every block heading
on the page was larger than the title of the page itself, and on a phone the
banner sat at 28px under h3 at 33px.

The banner now takes `--font-size-h1`, the fluid clamp the compiler emits
included, and the literal range stays only as a last resort for a page rendered
without a compiled theme.

**What changes on a site:** the banner title takes the h1 size of the theme,
which is usually larger, on small screens especially. It is now adjusted where
it should be, in **Typography > h1**. To keep a banner that is smaller than the
h1 of the site, set the variable that was always meant for it:

```css
.iw-page-hero__title { --iw-page-hero-title-size: clamp(1.75rem, 4vw, 3rem); }
```

Weight and line height are unchanged: a title over a photograph has legibility
constraints the scale knows nothing about. The subtitle keeps its own range too,
being a tagline rather than a heading.

## One setting drives the type and the hover of every card (new, visual)

**Components > Cards** drove the article cards and nothing else. The Cards
block, which most pages are actually built from, lived on stylesheet defaults:
its title size, its text size and its hover were written in `app.css`, and the
hover of the article card title size was written in the compiler, where no
project could reach it at all.

Five families of card shipped five title sizes, between 1.0625rem and 1.25rem.
Two new fields now line them up, **Title size** and **Text size**, published as
`--iw-cards-title-size` and `--iw-cards-text-size`. Each family keeps a variable
of its own in front of the token, so one can still be tuned alone from a
stylesheet.

**Leave the two fields empty and nothing changes.** The tokens are then not
emitted at all and every family keeps the size it ships with.

**`cardHoverTransform` now defaults to `lift`** and reaches every family, where
it used to default to `none` and reach the article cards only. What you see
depends on whether the field was ever saved, and the two cases go opposite ways:

- **A theme that never saved it**, a preset or a fresh install, holds no value
  at all and takes the new default. Article cards start rising slightly on
  hover, the way the cards of the Cards block always have.
- **A theme saved while the default was `none`** holds that `none` in its
  tokens, and a stored value always wins over a default. The setting now reaches
  the Cards block too, so **its cards stop rising**. That is most sites in
  production.

There is no way to tell a deliberate `none` from an inherited one, so the stored
value is honoured either way. If the Cards block should keep its lift, set
**Components > Cards > Hover transform** to *Lift* once, which also gives the
article cards of that site the same hover.

To go the other way and keep every card still, *None* in the same field covers
both families.

The colours of a card are untouched and stay out of this section: a card inside
a block takes them from the colour variant, which is what keeps a block coherent
with itself.

---

## `article_templates.types` now filters (breaking, if you set it)

The whitelist was documented since it shipped and applied by nothing: the bundle
registered the whole article template directory whatever the list said. A project
pinning two types got three, along with the admin list tab and the security
context of the third.

It now does what it says. **If you configured `types`, check what it names
before upgrading**: a type left out is no longer registered at all, so its
articles lose their template in the admin.

```yaml
itech_world_sulu_tailwind_theme:
    article_templates:
        enabled: true
        types: ['news', 'event']   # blog_post really is absent now
```

Leaving `types` out keeps all three, which is the default and the common case.
Naming a type the bundle does not ship now stops the build instead of silently
registering nothing.

Internally the templates moved to one directory per type
(`config/templates/articles/news/iw_news.xml`), since Sulu registers directories
rather than files. Only projects that pointed at those paths themselves are
affected.

## Per-site settings (new)

A project serving several sites can now give each one its own iframe allowlist
and its own title editor buttons, through a `webspaces` table keyed by webspace
key. A site names only what it changes and inherits the rest, so nothing changes
for projects that do not write the table. See the README section
**Per-site settings** for the shape and for what is deliberately not overridable.

## Cloudflare Turnstile no longer uses pixelopen (breaking, if you use it)

The anti-spam field used to be backed by `pixelopen/cloudflare-turnstile-bundle`. That
package resolves its key pair when the container compiles and holds one pair for the whole
application, so a project serving several sites could only ever use one Cloudflare account.

The widget, the form field, the constraint and the token verification are now the bundle's
own, and the key pair is resolved per site.

**What to do:** nothing, if you configured Turnstile through
`itech_world_sulu_tailwind_theme.turnstile` — which the documentation has always presented
as the only place to configure it. `composer remove pixelopen/cloudflare-turnstile-bundle`
is safe once you upgrade. Keeping it installed is safe too: the bundle still feeds it the
project-wide pair, since that package refuses to boot without one.

**What changes if you wrote code against it:** the constraint to use in your own DTOs is
now `ItechWorld\SuluTailwindThemeBundle\Validator\Turnstile` instead of
`PixelOpen\CloudflareTurnstileBundle\Validator\CloudflareTurnstile`, and
`TurnstileVerifier` is injectable for a check outside a Symfony form.

Verification needs a HTTP client: `composer require symfony/http-client` if your project
has none.

## Key figures: pictograms, surfaces, columns and progress bars

### The pictogram now renders on every style (fixed)

`inline`, `progress`, `timeline` and `split` offered the picker in the form and
rendered nothing. An editor picking a pictogram on any of them saw nothing happen
and had no way to tell why. `KeyFigureIconContractTest` holds the rule.

**What changes visually:** a figure that carried an unused pictogram now shows it.
Blocks published on those four styles may therefore gain a pictogram you had picked
and given up on.

A sizing bug came out with it: `.iw-key-figure__icon-img` stretched the pictogram to
fill its slot, which only ever worked on the one style giving that slot a fixed
square. Everywhere else the slot sizes itself to its content, so the rule had nothing
to resolve against and an SVG with no intrinsic size rendered at 300px. The slot now
hands its size down like the card slot does, so `--iw-key-figure-icon-size` and the
per-figure size field both work on every style.

### The "with icons" style is gone (breaking, migration provided)

Six layout styles shipped, and two of them were the same one. `with_icons` was the
inline row with the pictogram rendered, and `inline` did not render it - not by
design, but because four of the six templates never included the icon partial.
They all render it now, so a figure with no pictogram draws no slot for one, which
is the whole of what the second style offered.

**Run the migration once, on every environment holding content:**

```bash
php bin/console iw-sulu:theme:migrate-block-styles --dry-run
php bin/console iw-sulu:theme:migrate-block-styles
php bin/console cache:pool:clear cache.app
```

It moves the blocks published on `with_icons` to `inline`, on pages, snippets and
articles alike, and drops the entry from the block styles of every theme stored in
the database. Both halves matter: a theme still naming `_style_with_icons.html.twig`
points the renderer at a file the bundle no longer holds.

**What changes visually:** the figures wrap in a centred row instead of sitting in a
grid of equal columns, and the pictograms come out at the default `3rem` rather than
the `4rem` / `5rem` that style forced. Each figure picks its own size in the form if
you want them larger.

**CSS hooks removed:** `.iw-block-key-figures--with-icons`, `.iw-key-figure--with-icon`,
`.iw-key-figure__icon--lg`, `--iw-block-key-figures-with-icons-gap`,
`--iw-key-figure-with-icon-padding`, `--iw-key-figure-icon-size-lg`,
`--iw-key-figure-icon-margin-bottom-lg`.

### The grid cards take the variant surface (breaking, visual)

`.iw-key-figure--card`, the card of the grid style, declared a padding and a
hairline border and **no background at all**, so no variant and no surface setting
could fill it - turning the paragraph surface on did nothing. It now uses the
enclosed-unit cascade every other card of the bundle uses, and its border comes
from the variant instead of being drawn unconditionally.

**What changes visually:** grid cards are filled on any variant that sets a
paragraph background, and lose their hairline on a variant that asks for no border.
To keep the old look:

```css
.iw-block-key-figures--grid-2x2 .iw-key-figure--card {
    --iw-key-figure-card-bg: transparent;
    --iw-key-figure-card-border: var(--color-border);
    border-width: 1px;
}
```

**CSS hook renamed:** `--iw-key-figure-border` → `--iw-key-figure-card-border`. The
name changed because its meaning did: it used to decide the colour of a border that
was always drawn, it now decides the colour of one the variant decides to draw.

### The grid holds 2 to 4 columns (new)

**Settings > Columns** says how many figures share a row, `auto` giving each one a
column of its own up to four. It was two and only two, so three figures left one of
them alone on a row. Past two columns the reading-width cap steps aside, through the
new `--grid-wide` modifier.

Published blocks keep two columns, which is the default of the field.

### Progress bars take a percentage of their own (new)

A figure on the progress style says two things - what is printed beside the label,
and how long the bar is - and one field answered both. So a figure reading
`Sulu 3.0` was cast to zero and drew an empty bar under a value that was never a
percentage.

**Settings > Bar percentage**, offered on that style alone, drives the bar. The
`Number` field is free text again: `Sulu 3.0`, `12/20`, `99%`, whatever the figure
actually says.

Published figures need no migration: an empty percentage reads the number when it is
one, which is what they all are. A figure carrying neither now draws **no bar**
rather than a bar at zero, which read as a measurement someone had taken.

**What changes visually:** the displayed value is printed as written, where the style
used to append a `%` to it. A figure published as `75` now reads `75` and not `75%`.
Write the sign in the field - it is what makes `12/20` and `Sulu 3.0` possible in the
same place, and a value that silently gains a unit cannot say anything else.

## Cards: title size and a centred pictogram

### The card title scales per block (new)

`--iw-cards-title-size`, under **Defaults > Cards**, sets the card title size for the
whole site, and two pixels separated it from the card text - a hierarchy nobody could
read. Raising it grew every card of every page.

**Settings > Title size** on the cards block scales the title for that block alone
(Normal, Large, Extra large), as a multiplier on the theme value rather than a size
of its own, so a site that already raised its titles keeps the proportion it chose.
It makes the cards block usable as a key figures block, which is what it was being
bent into.

### A centred card centres its pictogram too (fixed)

With **Content alignment** on centre and the pictogram above the title, the title and
the number centred and the pictogram stayed against the left edge. The head is a flex
column in that position, where the placement runs along `align-items` and not along
`justify-content`, and only the second was named.

## Tags and badges are one screen, and their hover is settable (breaking, admin)

The **Tags** sub-tab of Default settings becomes **Tags and badges**, and what it sets
now reaches everything wearing a label.

### `components_tagAccent` → `components_tagHoverText` (breaking, admin)

The Accent field painted nothing at rest: it drove the three properties of the hover
state - a 10% tint for the background, the colour itself for the text, a 30% tint for
the border - without its name saying which. It is replaced by three explicit fields,
**Hover text**, **Hover background** and **Hover border**.

`components_tagHoverText` alone still drives the whole state, the other two only part
with the calculation. An existing `components_tagAccent` pre-fills it, so a theme keeps
its look, and the old key is dropped on the next save.

**What changes visually:** the hover now tints the resting background instead of mixing
into `transparent`. A pill with a background used to turn *paler* under the pointer than
it was at rest, which read as the setting only applying on hover.

### A category badge follows the tags (fixed)

`.iw-category-badge` - the label a category wears in a meta row, an editorial hero or a
sidebar - read `--color-primary-100` / `--color-primary-700` straight from the
stylesheet, reachable from no setting at all. Only the badge *of a card* was settable,
under Cards.

Every badge field now falls back to its tag counterpart (colours, radius, text size,
padding, gap), and the card badge falls back to the site-wide badge. A theme that styles
its tags gets matching badges everywhere without setting anything twice, and setting a
badge field parts the two.

**What changes visually:** a theme that set tag colours and left the badge alone now has
badges in those colours rather than in the primary tint.

### Tag colours reach a dark hero (fixed)

The tag colours were written as `--color-surface-*` tokens, which the pill only reads as
a fallback. The dark hero of the editorial style sets `--iw-tag-text` and
`--iw-tag-border` on the wrapper to lighten the pills, and a fallback is never reached
once the variable it backs is defined - so the setting lost in the one place the pills
sit on a photograph, leaving white text on a pale background.

The compiler now writes the pill's own variables, through `:where(.iw-tag)` so the rule
carries no specificity: a class on the pill itself - a colour variant, a card badge -
still outranks it.

### The sidebar article style has a bottom margin (fixed)

The *sidebar* blog style empties the article footer, and nothing stood between its last
widget and the site footer. Its two-column body is now a `.iw-article-page__columns`,
with `--iw-article-page-columns-gap-top` and `--iw-article-page-columns-gap-bottom`
(`2rem` / `4rem`).

## The excerpt image is read at all (fixed, breaking for overrides)

Every article listing served the hero image, whatever the excerpt image said. No
error, no warning: the page stayed correct, with the wrong picture. The share
thumbnails had it too, so a post carefully given its own excerpt image was shared
under its banner.

The templates asked for the excerpt image in the plural, at a path Sulu 3 does not
have:

```xml
<!-- before -->
<param name="excerptImages" value="excerpt.images"/>
<!-- after -->
<param name="excerptImage" value="excerpt.image"/>
```

Sulu 2 carried a `media_selection` there. Sulu 3 declares a single
`single_media_selection` in `content_excerpt_metadata.xml`, stored under the
`image` key and read by `ExcerptInterface::getExcerptImage()`. There is no
collection any more, and no `images` at all. Asked for a field the excerpt form
does not declare, `ExcerptTaxonomyResolver` returns `null` by construction, so the
fallback chain of the templates always went one step further, to `heroImage`.

### What you get back

The parameter is renamed along with its value, because a plural name for a single
image is what put the wrong path there in the first place. The nested fallback
stays, singular as well: `article.excerpt.image`. The listing page and the
upcoming and past events sources build their items with `ArticleItemResolver`,
which keeps the excerpt under `excerpt` and declares no alias, so a chain going
from `excerptImage` straight to `heroImage` serves the banner on all of them.

### Overriding templates (breaking)

A template of yours reading `article.excerptImages` now reads `null`. Rename it:

```twig
{# before #}
{% set articleImage = article.excerptImages|default(article.excerpt.images|default(article.heroImage|default(null))) %}
{# after #}
{% set articleImage = article.excerptImage|default(article.excerpt.image|default(article.heroImage|default(null))) %}
```

The value is a resolved `Sulu\Bundle\MediaBundle\Api\Media`, not an id and not a
collection, exactly like `heroImage` since the single selection. Pass it straight to
`sulu_resolve_media()`, which takes an object as readily as an id, and drop any
`is iterable` / `|first` handling around it:

```twig
{# before #}
{% if articleImage is iterable and articleImage|length > 0 %}
    {% set imgId = articleImage.ids|default(articleImage)|first %}
{% else %}
    {% set imgId = articleImage %}
{% endif %}
{% set imgMedia = sulu_resolve_media(imgId, app.request.locale) %}
{# after #}
{% set imgMedia = sulu_resolve_media(articleImage, app.request.locale) %}
```

The SEO partials moved the same way, from `extension.excerpt.images.ids|first` to
`extension.excerpt.image`. Published content is untouched: the parameter name lives
in the template, never in the database, so nothing needs migrating and no image has
to be re-selected.

## Linked pages carousel: the arrows follow the controls colour (visual)

The arrows of the carousel style read the separator colour of the variant for
their veil, while the dots next to them read the controls colour. A variant with
a pink rule and navy text put pink arrows next to navy dots in the same block.

Both now follow the cascade every control over content uses: the block hook
`--iw-block-linked-pages-nav-color`, then the theme setting **Navigation > Arrows
and dots** (`--iw-controls-on-content-color`), then the surrounding text. The
chevron is drawn in that colour, the veil is a 10% tint of it (20% on hover).

**What changes on a site:** the arrow veil switches from a tint of the separator
to a tint of the text, or of the controls colour when the theme sets one. A
project preferring the separator colour can set the hook to it, which moves the
dots along with the arrows:

```css
.iw-block-linked-pages--carousel {
    --iw-block-linked-pages-nav-color: var(--iw-variant-hr-color, var(--color-primary));
}
```

## Button pictograms: size and spacing move to the button settings (admin)

The space between a button pictogram and its label left **Defaults > Blocks** for
**Buttons > Global button settings**, next to a new **Icon size**. The pictogram
size of a button gains a *Default* option, now the empty value: it takes the theme
icon size, which stays on *Automatic* (follows the label, 24px at most) until set.
*Automatic* stays available on the button (stored as `auto`) to follow the label
whatever the theme sets.

**Stored data:** the gap moves from `tokens.defaults.buttonIconGap` to
`tokens.buttonsGlobal.iconGap`, next to the new `tokens.buttonsGlobal.iconSize`.
Nothing to migrate by hand. A theme not saved since keeps its gap, read from the
old key, and the first save of any tab moves it.

**CSS:** the theme writes `--iw-button-icon-default-size` when a size is set. It
sits below the size picked on the button, so `--iw-button-icon-size` keeps
overriding both.

## The footer has colors of its own (breaking, migration provided)

The footer was colored by a block variant (**Theme > Footer > Color variant**,
`footerConfig.variant`). A variant is made for content blocks, and the footer only
read a few of its colors, so any combination it did not hold (white links with an
orange hover over a navy background) took a variant created for the footer alone,
offered afterwards in the variant picker of every block.

**Theme > Footer > Colors** replaces it, like the menu colors: background, text,
column titles, links, links on hover, accent, divider, social icons and their
hover, each stored in `footerConfig.colors` and published as an `--iw-footer-*`
custom property. A new **Mute secondary text** setting, on by default, keeps the
opacity the footer always dimmed its secondary text with. See [footer.md](footer.md#colors).

### Nothing has to run before deploying

A theme still holding `footerConfig.variant` renders with the colors that variant
painted: the compiler and the admin form read them through it, an empty variant
meaning the first one as before, and a color already set wins. Saving the footer
form writes them down.

The variant mapped onto the footer colors as follows:

| Variant color | Footer color |
|---------------|--------------|
| `blockBg` | `bg` |
| `paragraph` | `text` |
| `title` | `title` |
| `link` / `linkHover` | `link` / `linkHover` |
| `hr` | `divider` |
| `highlight` | `accent` |

### Writing the colors down

```bash
php bin/adminconsole iw-sulu:theme:migrate-footer-colors --dry-run
php bin/adminconsole iw-sulu:theme:migrate-footer-colors
php bin/adminconsole iw-sulu:theme:compile
```

It writes the colors of each footer variant into `footerConfig.colors`, keeping any
color already set, then removes `footerConfig.variant`. Safe to run twice. As long
as the variant is stored, an empty footer color keeps following it, so clearing a
color in the admin only means "transparent" or "inherited" once the command has run.
`iw:tailwind-theme:check` lists the themes still waiting for it.

Production entrypoints do not run the `iw-sulu:theme:migrate-*` commands. Run this
one by hand on each environment.

### What no longer follows the variant (breaking, visual)

Two things the variant drew on the footer have no footer setting, and are gone as
soon as the bundle is deployed. The command names the themes concerned and the CSS
bringing them back:

- **The separator settings.** The variant `hr` rules outranked `.iw-footer__divider`,
  so a variant with *No separator* or *Image* hid the footer divider, and a dashed,
  dotted or wavy separator drew it that way. The divider is now a plain rule in the
  divider color.
- **The block border.** The `<footer>` carried `data-has-border`, so a variant with a
  block border framed the whole footer. It no longer does.

```css
/* Hide the divider, as a variant without separator did */
.iw-footer__divider { display: none; }

/* Frame the footer again */
.iw-footer { border: 1px solid var(--color-border); }
```

### Template overrides (breaking)

The `<footer>` of `_columns`, `_centered` and `_minimal` no longer carries
`.iw-variant--<slug>`, `data-has-bg` or `data-has-border`. `_footer_social` lost its
inline `<style>`: the icons are recolored by the compiled stylesheet, from
`--iw-footer-social` then the link color.

The footer therefore publishes no `--iw-variant-*` property to what it holds. The
bundle puts nothing there that reads them, but a project template adding a form or
a button following its variant inside the footer should put `.iw-variant--<slug>` on
the zone holding it.

The site name next to the footer logo sits inside the brand link, and keeps taking
the link color, as it did under the variant.

## Side panels draw no border by default (visual)

The filter sidebar and the table of contents always drew a 1px border, even with
no border color set anywhere. The surface border color resolves to an auto tint
when it is empty, so "nothing set" still meant a grey frame, while the cards
beside them had none.

Both panels now follow the cards: no border color, no border. Setting **Border**
on the sidebar (Articles > Filters and contents), or **Border color** in the theme
surfaces, brings it back. The panels keep their auto background, which is what
sets them apart from the page.

Fields, tags, share buttons and the "Filters" toggle are untouched. They keep a
border whatever happens, since they would vanish without one.

### Overriding CSS (breaking)

A stylesheet setting `--iw-article-filters-border` to a color now gets no border
either, as the width defaults to `0`. Set the width beside it:

```css
.iw-article-filters__form {
    --iw-article-filters-border: #d4d4d8;
    --iw-article-filters-border-width: 1px;
}
```

The table of contents reads `--iw-toc-border-width` the same way. A full
`--iw-toc-border` shorthand keeps working as before.

## Event venue becomes a Sulu location (breaking, content)

The **Location** of an `iw_event` article was a free-text line, which gave search
engines a name and no address. It is now Sulu's `location` field, labelled
**Address**: an address search with a map, storing the street, postal code,
town, country and coordinates. The title of the address is the name of the
place. **Venue** (`venue`), a text field, holds the name while no address is
searched, and hides in the admin once one is. The event page shows the address
under the name, and the structured data carries a `PostalAddress` and
`GeoCoordinates`.

A ticked **Show a link to the map** adds a "View on the map" link (OpenStreetMap)
under the address, when the location has coordinates. It is off by default.

### Existing content

Sulu does not read the former text as a location: an event not migrated shows no
venue. Run once, on every environment holding events:

```bash
php bin/console iw-sulu:theme:migrate-event-location --dry-run
php bin/console iw-sulu:theme:migrate-event-location
php bin/console cache:pool:clear cache.app
```

The former text becomes the **Venue**, and the location is left empty, on
draft, live and historical rows, in every locale. It can be run twice. The
command is not run by any deployment hook, on purpose: it rewrites content.

The command writes in SQL, which Sulu's HTTP cache never hears of, so it clears
that cache itself. `cache:pool:clear` and `cache:clear` do not reach it: it
lives in `var/share/<env>/http_cache`, which a container restart keeps when
`var/` is a volume. Behind Varnish or another proxy, purge it there.

The structured data then reads the venue as both the name and the address, which
is enough to clear the Search Console warning. To show a real address and
coordinates, open each event and search its address in the **Address** field.
The search fills the title of the address with the full address: replace it
with the venue name, which **Venue** stops showing once the address is chosen.

#### Events migrated by an earlier version of the command

Before the venue field, the command stored the former text as the title of a
location with no coordinates. Sulu's admin cannot open such a value: the event
form stays blank, and the browser console shows `Invalid LatLng object:
(undefined, undefined)`. The same command repairs it, on every version of the
row: the title becomes the venue and the location is emptied. A venue already
typed is kept.

```bash
php bin/console iw-sulu:theme:migrate-event-location --dry-run
php bin/console iw-sulu:theme:migrate-event-location
php bin/console cache:pool:clear cache.app
```

The dry run lists those rows as `location without coordinates`. A location the
address search filled, with coordinates, is never touched.

A project whose own event template copied the `location` text field names it:

```bash
php bin/console iw-sulu:theme:migrate-event-location --template=iw_event --template=app_event
```

### Template overrides (breaking)

`articles/common/_event_info_card.html.twig` now receives `venue`, the name of
the place, `location` as a Sulu location value or null rather than a string,
and a new `showMapLink` flag. An override printing `{{ location }}` prints an
array: print `location.title`, falling back on `venue`, and
`iw_sulu_tailwind_theme_location_address(location)` for the address. An
override of `seo/_jsonld_event.html.twig` reads the name the same way.

## Events get a price and a registration link (new)

An `iw_event` article gains a **Pricing and registration** section: **Paid**, a
**Price** shown once it is ticked, and an optional **Registration or ticketing
link**. The page shows "Free" or the price, and the structured data always
carries an `Offer`, which clears the Search Console warning about `offers`.

### Existing content

Events written before have the box unticked, so they now read as **free**, on the
page and for search engines. Open the paid ones, tick **Paid** and type the
amount. No command can do it, the price was never stored.

The currency defaults to `EUR`. A site selling in another one sets
`events.currency` (see [Events](events.md#price-and-registration)).

### Template overrides

`articles/common/_event_info_card.html.twig` takes three new variables:
`isPaid`, `priceLabel` (from `iw_sulu_tailwind_theme_event_price(content)`) and
`ticketUrl`. An override that does not pass them shows every event as free.

## Events get speakers, and Sulu contacts are named again (new, fixed)

An `iw_event` article gains a **Speakers** section (schema.org `performer`), up to
ten entries of the same three kinds as the organizer: a free name, a Sulu contact
or a Sulu organization. The page shows them in a "With" row, and the structured
data carries them with the website of their card.

The organizer and the speakers share one fragment,
`config/templates/fragments/event-party-types.xml`. A project template that
copied the organizer block can include it instead.

### Sulu contacts and organizations had no name (fixed)

An organizer, or an additional article author, picked as a **Sulu contact** or a
**Sulu organization** showed no name on the page and was missing from the
structured data. Sulu 3 resolves those selections into API objects, and the name
was only read from an array. Both shapes are read now, nothing to do on existing
content.

### Translations

The admin keys `article.organizer_name`, `article.organizer_url`,
`article.organizer_contact_select` and `article.organizer_organization_select` are
replaced by the `article.event_party_*` keys of the shared fragment. A project
overriding them in its own translation files renames them.

## Article structured data: dateModified, author links, publisher (new)

The JSON-LD of news items and blog posts gains:

- **`dateModified`**: the **Last modified** date of the Settings tab when an editor
  set it, otherwise the date of the last publication. It used to come out only in
  the first case.
- **`url` on authors**: the **Website** of the Sulu contact or organization card,
  or of the contact behind the primary author. A free-name author gets a new
  **Website** field.
- **`publisher`**: the site name and desktop logo of the theme menu.

See [Structured data of articles](structured-data.md).

### Controller (breaking for template overrides)

The three article templates are now rendered by
`ItechWorld\SuluTailwindThemeBundle\Controller\Website\ArticleController`, an
extension of Sulu's `ContentController` that adds `iwContentChanged`. A project
that copied an article template keeps Sulu's controller and therefore gets no
fallback date: switch its `<controller>` to the bundle's.

## Breadcrumb structured data in JSON-LD (changed)

The schema.org `BreadcrumbList` used to be microdata on the visible trail. It is
now JSON-LD in the `<head>`, filled by `pages/default.html.twig`,
`pages/article_listing.html.twig` and the article base template.

- It comes out even when the breadcrumb is not displayed, and always starts at
  the home page.
- An item without a name is skipped, instead of producing an empty `name` that
  makes Google reject the whole list. The home page alone emits nothing.
- `components/_breadcrumbs.html.twig` loses its `itemscope` / `itemprop`
  attributes, and the link text is no longer wrapped in a `<span>`. A project CSS
  rule written against `.iw-breadcrumbs__link span` must target
  `.iw-breadcrumbs__link` instead. The current item gains `aria-current="page"`.
- The `<nav>` label is translated (`iw_sulu_tailwind_theme.breadcrumbs_label`)
  instead of the fixed English "Breadcrumb".
- A project page template of its own adds the `seo_structured_data` block shown
  in [Structured data](structured-data.md#breadcrumb-trail) to keep the trail.

## Images get a srcset (new)

The content formats (`iw_theme_16_9`, `iw_theme_4_3`, `iw_theme_1_1`,
`iw_theme_3_4`, `iw_theme_a_series`, `iw_theme_hero`) gain smaller versions of the
same ratio, named `<format>_w<width>`. `blocks/common/_image.html.twig` offers them
in a `srcset` with a `sizes`, and the bundle's blocks, article cards and galleries
pass the share of the container they take, so a card no longer downloads a file
two or three times wider than itself.

- Nothing to do: an image a project template renders through the partial gets the
  `srcset` too, with `sizes="100vw"`, which is never worse than before. Passing a
  real `sizes` is what saves the bytes, see
  [Width variants and srcset](twig-reference.md#width-variants-and-srcset).
- A format of the project named `<format>_w<width>` is picked up as a variant of
  `<format>`. It must keep that format's ratio.
- A media cropped by hand in a format keeps its single size there, its crop
  always shown. The variants are `internal`, out of the crop tool.
- Sulu generates a variant the first time it is asked for, so the media cache
  grows by a few smaller files per picture.

## Consent: grants last for the page view, the placeholder click is cancelable (changed)

Two projects wiring a cookie manager ended up with the same adapter, working
around the same two defaults. They change.

- **`grant()` no longer stores anything by default.** A cookie manager is the
  memory and re-emits its state on every page, so the `{ remember: false }` every
  adapter passed is now the default and can go. Only a click on the bundle's own
  placeholder in `placeholder` mode is stored, and those stored clicks are not
  read in `delegated` mode: a stale one can no longer load an embed past a
  refusal made in the manager. Pass `{ remember: true }` to keep the old
  behaviour for a grant of your own.
- **`iw:consent-request` is cancelable, and adapters must cancel it.** An adapter
  that opens its manager now calls `event.preventDefault()`. Left uncancelled,
  the bundle takes the click as the visitor's consent and loads the content for
  the page view. That is the fallback for a manager blocked by a content
  blocker, where the button used to do nothing. An adapter written for the
  previous version opens its manager **and** loads the content: add the
  `preventDefault()`, only when the manager is loaded.
- `revoke('*')` now unloads every embed and forgets every stored click, and
  `window.iwConsent.services()` lists the services the page waits on.
- **A "Manage cookies" button** can be turned on in **Footer > Display options**
  of the theme, replacing the one each project wired by hand. It dispatches a
  cancelable `iw:consent-preferences` event: add it to the events your adapter
  opens the manager on. Left uncancelled, the visitor reads that the manager
  could not open (a browser extension blocking it) instead of pressing a button
  that does nothing.

The adapters of [Consent](consent.md#adapters) are updated, and gain
vanilla-cookieconsent and Axeptio loaded by Google Tag Manager.

## Maps wait for consent (new)

A Leaflet map no longer requests tiles as the page shows. Unless the site's
`consent.mode` is `none`, it shows the consent placeholder, with the address
under it, and starts once its tile server is granted: `openstreetmap`, `carto`,
or `maps` for a custom tile URL.

- A site with a cookie manager declares that key in it, as it does `youtube`.
  Until then, its maps stay on the placeholder (the click loads them for the
  page view when the manager does not take it).
- The wrapper `.iw-location-map-consent` takes the sizing classes of the map
  while it waits. A project CSS rule sizing `.iw-location-map` from outside
  should size the wrapper too.
- The placeholder markup moved to `components/_consent_placeholder.html.twig`,
  shared by embeds and maps. Its classes are unchanged.

## Google fonts served by the site (new)

`iw_sulu_tailwind_theme_fonts_link()` and the `@import` of the compiled theme
CSS now point at a copy of the theme's Google fonts served by the site, under
`/iw-theme/fonts/`, instead of `fonts.googleapis.com`. No visitor IP address
reaches Google any more.

- Nothing to change in a template. Compile the themes again
  (`php bin/console iw-sulu:theme:compile`): a stylesheet compiled before keeps
  its `@import` from Google. Compiling downloads the fonts. Add
  `php bin/console iw-sulu:theme:fonts-download` to the deploy steps anyway, it
  reports a server that cannot reach Google.
- The route comes with the bundle's controller import
  (`@ItechWorldSuluTailwindThemeBundle/src/Controller/`). A project serving
  `/iw-theme/` from its web server directly must let `/iw-theme/fonts/` through.
- A server that cannot reach Google keeps the Google stylesheet, with a logged
  warning. `fonts.self_host: false` keeps it on purpose.
- A cookie manager listing Google Fonts as a third party can drop it.


## A picture for every consent placeholder (new)

**Default settings > Images > Consent** of the theme sets the picture shown
behind the waiting message of iframes, code blocks, videos and maps. A block or
a video preview image picking its own keeps it. The texts stay translations, so
they follow the page language: reword them in the project's
`translations/messages.<locale>.json`, see
[Consent](consent.md#the-placeholder-for-the-whole-site).

## A third-party services inventory, and a list for the service of a block (new, changed)

The consent placeholder now names the company receiving the visitor's data
and links its privacy policy. YouTube, Vimeo, OpenStreetMap and CARTO come
described, a project describes its own services, and editors complete them per
locale in the new **Third-party services** snippet. See
[Consent](consent.md#the-third-party-services-inventory).

- **The Service name field of the iframe and code blocks is now a list.** It
  offers the bundle's keys, the ones of `consent.services`, and **Other
  third-party content** (`embed`). A key typed before keeps working on the
  site, but shows empty in the admin until it is declared. Run
  `php bin/console iw:tailwind-theme:check`: the **Consent services** row
  names the undeclared keys, declare each one under
  `itech_world_sulu_tailwind_theme.consent.services`.
- **A custom tile server** (`maps`) is named in the placeholder as "the map
  provider" until the project describes it under `consent.services.maps`.
- **A generic embed** reads "provided by a third-party service" instead of
  showing the `embed` key. Under a cookie manager it loads only once the
  manager grants `embed`, which none does on its own: in `delegated` mode the
  console says so. Pick the block's service, or declare **Other third-party
  content** in the snippet and in the manager.
- **A project adapter** feeding its manager a list of services written in
  JavaScript can read it from the snippet with
  `iw_sulu_tailwind_theme_third_party_services()`, and drop its own check of
  undeclared services: in `delegated` mode the bundle logs one in the console.
- **A template override** of `components/_consent_placeholder.html.twig`
  should take the new `.iw-embed__consent-provider` line and the
  `data-consent-declared` attribute of the placeholder. The video widget and
  the map no longer pass a `serviceLabel`: the name comes from the inventory.

## Site identity in JSON-LD (new)

The home page can now tell search engines who the site belongs to: an
`Organization`, a `LocalBusiness`, a `ProfessionalService` or a `Person`, with
its contact details, its address or only its town, the places it serves, its
opening hours and its profiles elsewhere. Local searches ("developer + town")
need it.

- Create a snippet with the new **Site identity** template and assign it to the
  **Site identity (search engines)** area of each site. Nothing is emitted
  until then.
- The default page and article listing templates add it to the home page. A
  project page template used for the home page includes
  `seo/_jsonld_site_identity.html.twig`, see
  [Site identity](structured-data.md#site-identity).
- The `publisher` of news items and blog posts becomes that entity, under the
  same `@id`. A site without an identity keeps the publisher built from the
  site name and logo of the theme menu.
- A project adds LocalBusiness subtypes with `site_identity.extra_types`.
- `iw:tailwind-theme:check` reports, per site and locale, an identity without a
  name, a local business with neither an address nor a served area, and an
  opening slot it had to leave out.

## Every card animates on hover (changed)

The Cards block moved on hover only for the cards that are links, with no
setting saying so, and never applied the image effect of **Blocks > Cards**.
Every card of a block now animates by default: movement, image effect and
hover shadow. Testimonials in cards do too.

- **Blocks > Cards** and the **Cards** tab get **Apply only to cards with a
  link**, off by default. On, a card that is not a link gets no hover at all
  and keeps its resting look. A theme saved before behaves as off.
- Sites whose cards were not links will see them move, and their images
  zoom: the image effect defaults to a subtle zoom. Set the animations to
  **None**, or turn the new setting on, to keep them still.
- **A template override** of `blocks/cards/_card.html.twig` or of
  `blocks/testimonial/_style_cards.html.twig` adds the classes returned by
  `iw_sulu_tailwind_theme_card_hover_classes()`. The hover now hangs off
  `.iw-card--hover` and `.iw-testimonial--hover`, not off `a.iw-card` or
  `.iw-testimonial`. A project template drawing `.iw-card` elements calls the
  same function, see the [Twig reference](twig-reference.md).
