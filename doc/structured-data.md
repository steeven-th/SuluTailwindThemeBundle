# Structured data of articles and pages

Every article template fills the `seo_structured_data` block of the base template with schema.org JSON-LD: `NewsArticle` for a news item, `BlogPosting` for a blog post, `Event` for an event. This page covers news items and blog posts, the [identity of the site](#site-identity) on its home page, and the [breadcrumb trail](#breadcrumb-trail) of every page and article. Events have their own fields and are described in [Events and agendas](events.md).

## What an article carries

```json
{
    "@context": "https://schema.org",
    "@type": "NewsArticle",
    "headline": "Mon Approche Prévention",
    "datePublished": "2026-10-08T14:14:32+00:00",
    "dateModified": "2026-10-21T09:02:11+00:00",
    "author": { "@type": "Person", "name": "Adam Ministrator", "url": "https://adam.example.com" },
    "publisher": {
        "@type": "Organization",
        "name": "My site",
        "url": "https://example.com/fr",
        "logo": { "@type": "ImageObject", "url": "https://example.com/uploads/media/iw_theme_logo_desktop/..." }
    },
    "image": "...",
    "description": "...",
    "mainEntityOfPage": { "@type": "WebPage", "@id": "..." },
    "articleSection": "Prévention",
    "keywords": "santé, travail"
}
```

| Property | Source |
|---|---|
| `datePublished` | **Authored** date, Settings tab |
| `dateModified` | **Last modified** date when an editor set it in the Settings tab, otherwise the date the article was last published in this language. Left out when it would come before `datePublished` |
| `author` | The primary author and the additional authors, see below. One gives an object, several a list |
| `publisher` | The entity of the [Site identity](#site-identity) snippet, under the same `@id` as on the home page. Without one, the site name and the desktop logo set in the theme menu. Left out when there is neither |
| `image` | The excerpt image, else the hero image, in the `iw_og_image` format. An `ImageObject` with `creditText` (the **Credits** of the media) and `copyrightNotice` (its **Copyright information**) when either is filled, which Google Images shows next to the picture. A plain address otherwise. Events do the same |
| `articleSection`, `keywords` | First category, and the tags, from the Excerpt tab |

## Authors

Each author is a `Person`, or an `Organization` for a Sulu organization, always with the full name whatever the display format chosen for the page. The `url` is:

| Author | `url` |
|---|---|
| Primary author (a Sulu user) | the **Website** of the user's contact card |
| Free name | the **Website** typed next to it (https or http) |
| Sulu contact | the **Website** of the contact card |
| Sulu organization | the **Website** of the organization card |

A website typed without a scheme on a contact card (`www.example.com`) is completed with `https://`. Anything else that is not a web address is left out. Google recommends an author `url` to tell authors apart, it is not shown on the page.

## The publication date in a template of your own

Sulu's `ContentController` hands templates `lastModified`, which is empty unless an editor filled it in, and nothing about the last publication. The article templates of the bundle use `ItechWorld\SuluTailwindThemeBundle\Controller\Website\ArticleController` instead, which adds `iwContentChanged`, the date the dimension being rendered was last saved. A project article template wanting the same fallback names it:

```xml
<controller>ItechWorld\SuluTailwindThemeBundle\Controller\Website\ArticleController::indexAction</controller>
```

## Site identity

Search engines learn who a site belongs to from a node on its home page: a company, a local business, a person. Without it, a local service provider does not show up on "developer + town" searches, however good its pages are. The bundle publishes that node from the **Site identity** snippet.

### Setting it up

1. Create a snippet with the **Site identity** template and fill it in.
2. Assign it to the **Site identity (search engines)** area of the site, in the settings of the webspace (**Default snippets**).

Each site reads the snippet of its own area, so two sites of one project can speak for two different entities, a publishing brand and a person for instance. A site without a snippet in that area, or with a snippet without a name, emits nothing. The snippet is translated like any other: each locale publishes its own description.

The identity lives in a snippet rather than in the theme because one theme can serve several sites, and rather than in the YAML because it is typed by the editors of the site and translated.

### The fields

| Field | Becomes | Applies to |
|---|---|---|
| **Type** | `@type`. See [choosing the type](#choosing-the-type) | all |
| **Name**, **Short description** | `name`, `description` | all |
| **Job title** | `jobTitle` | Person |
| **Founder** | `founder`, a `Person` | all but Person |
| **Website** | `url`. Empty: the address of the site | all |
| **Price range** | `priceRange` ("€€", "From €400") | local types |
| **Logo** | `logo`. Empty: the desktop logo of the theme | all but Person |
| **Image** | `image`, in the `iw_og_image` format | all |
| **Phone**, **Email** | `telephone`, `email` | all |
| **Published address** and **Address** | `address`, a `PostalAddress`. See below | all |
| **Served area** | `areaServed`, each place a `City`, an `AdministrativeArea` or a `Country` | all but Person |
| **Publish opening hours** and **Opening slots** | `openingHoursSpecification` | local types |
| **Profiles** | `sameAs`, followed by the links of the social media snippets of the site, without duplicates | all |

A field a type cannot carry is hidden from the form and left out of the JSON-LD, as schema.org does not give it to that type.

**The address is not published by default.** A provider working from home picks what goes out:

| Published address | Output |
|---|---|
| None (default) | No `address`. The served area places the entity |
| Town, postal code and country only | `postalCode`, `addressLocality`, `addressCountry`, without the street nor the coordinates |
| Full address, with coordinates | The street too, and `geo` for the local types, from the point placed on the map |

**Opening slots** follow the schedules of Sulu's block settings: days, an opening hour and a closing hour. A business closed at lunch adds a morning slot and an afternoon slot for the same days. A day in no slot is closed. Leave **Publish opening hours** off for a business open by appointment only. Seasonal hours and exceptional closures are not covered. A slot missing a day or an hour, or closing before it opens, is left out, and `iw:tailwind-theme:check` names it.

### Choosing the type

| Type | For |
|---|---|
| `Organization` (default) | A company, an association, a publisher, without a place customers come to or a local area |
| `LocalBusiness` | A business serving a town or a region: shop, agency, craftsman |
| `ProfessionalService` | A local business selling a service: developer, consultant, lawyer, accountant |
| `Person` | A personal site: portfolio, blog, CV |

`LocalBusiness`, `ProfessionalService` and the types a project adds are the **local types**: they get the coordinates, the price range and the opening hours. Google treats a local type with neither an address nor a served area as incomplete, which `iw:tailwind-theme:check` reports.

A more precise LocalBusiness subtype is declared by the project. It is offered under its schema.org name:

```yaml
itech_world_sulu_tailwind_theme:
    site_identity:
        extra_types: [Restaurant, Dentist]
```

The names are checked when the container compiles (a schema.org type name, starting with a capital letter). Removing a type from the list makes the snippets still using it publish an `Organization`.

### What the home page carries

The default page template and the article listing template add it to the home page, the root of the page tree. A provider working from home in Tarbes, without a published address:

```json
{
    "@context": "https://schema.org",
    "@graph": [
        {
            "@type": "ProfessionalService",
            "@id": "https://example.com/fr/#organization",
            "name": "Ada Martin",
            "description": "Web developer in Tarbes",
            "url": "https://example.com/fr",
            "logo": "https://example.com/uploads/media/iw_theme_logo_desktop/...",
            "telephone": "+33 6 00 00 00 00",
            "areaServed": [
                { "@type": "City", "name": "Tarbes" },
                { "@type": "AdministrativeArea", "name": "Hautes-Pyrénées" }
            ],
            "sameAs": ["https://g.page/...", "https://www.linkedin.com/in/...", "https://github.com/..."]
        },
        {
            "@type": "WebSite",
            "@id": "https://example.com/fr/#website",
            "name": "My site",
            "url": "https://example.com/fr",
            "inLanguage": "fr",
            "publisher": { "@id": "https://example.com/fr/#organization" }
        }
    ]
}
```

A shop with its full address and a lunch break:

```json
{
    "@type": "LocalBusiness",
    "@id": "https://example.com/fr/#organization",
    "name": "La Boutique",
    "address": {
        "@type": "PostalAddress",
        "streetAddress": "12 rue Foch",
        "postalCode": "65000",
        "addressLocality": "Tarbes",
        "addressCountry": "FR"
    },
    "geo": { "@type": "GeoCoordinates", "latitude": 43.2328, "longitude": 0.0781 },
    "priceRange": "€€",
    "openingHoursSpecification": [
        { "@type": "OpeningHoursSpecification", "dayOfWeek": ["https://schema.org/Monday", "https://schema.org/Tuesday"], "opens": "09:00", "closes": "12:00" },
        { "@type": "OpeningHoursSpecification", "dayOfWeek": ["https://schema.org/Monday", "https://schema.org/Tuesday"], "opens": "14:00", "closes": "18:30" }
    ]
}
```

The `@id` is the root of the site followed by `#organization`, or `#person` for a person. The other pages do not repeat the entity: the articles name it as their `publisher`, with its `@id`, name, URL and logo, since a bare `@id` would point at nothing visible on that page. `WebSite.name` is the site name of the theme menu, else the name of the entity.

### In a template of your own

A project page template used for the home page includes the partial in its `seo_structured_data` block:

```twig
{% block seo_structured_data %}
    {{ parent() }}
    {% if iw_sulu_tailwind_theme_is_homepage(resource|default(null)) %}
        {% include '@ItechWorldSuluTailwindTheme/seo/_jsonld_site_identity.html.twig' %}
    {% endif %}
{% endblock %}
```

See [the Twig functions](twig-reference.md#iw_sulu_tailwind_theme_site_identity_graphlocale) to build a node of your own.

## Breadcrumb trail

Pages and articles also carry a `BreadcrumbList`, rendered in the `<head>` by `components/_breadcrumb_auto.html.twig` with `output: 'jsonld'`. It is filled from the same Sulu page trail as the visible breadcrumb, with three differences:

- **It does not depend on the display settings.** Search engines get the trail even when the breadcrumb is turned off for pages or articles, and the trail always starts at the home page, whatever the **Home link** setting says.
- **No item comes out without a name.** Google rejects the whole list over a single empty `name`. A page without a title in the current locale is skipped, and an untitled home page falls back to the **Home label** of the theme, then to the translated "Home".
- **The home page alone emits nothing.** A trail of a single item tells nothing.

```json
{
    "@context": "https://schema.org",
    "@type": "BreadcrumbList",
    "itemListElement": [
        { "@type": "ListItem", "position": 1, "name": "Accueil", "item": "https://example.com/fr" },
        { "@type": "ListItem", "position": 2, "name": "Nos outils", "item": "https://example.com/fr/nos-outils" },
        { "@type": "ListItem", "position": 3, "name": "Les ordonnances de prévention" }
    ]
}
```

The current page, last of the list, has no `item`, as Google recommends. The visible component, `components/_breadcrumbs.html.twig`, carries no microdata, so a page has a single list. A project page template wanting the trail fills the block the same way:

```twig
{% block seo_structured_data %}
    {{ parent() }}
    {% include '@ItechWorldSuluTailwindTheme/components/_breadcrumb_auto.html.twig' with {
        output: 'jsonld',
        context: 'page',
        pageUuid: resource.uuid|default(null),
    } only %}
{% endblock %}
```
