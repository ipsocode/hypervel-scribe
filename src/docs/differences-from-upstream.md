# Differences from upstream

hypervel-scribe is a port of [`knuckleswtf/scribe`](https://github.com/knuckleswtf/scribe), and it
keeps upstream's behavior except where this page says otherwise.

## An MCP server for the generated docs

The package can serve the generated docs to AI clients over MCP, which `knuckleswtf/scribe` does
not do. It lives in the `scribe.mcp` config group and the `Ipsocode\Scribe\Mcp\` classes, and it
is off unless you enable it. See [MCP server](mcp.md).

## Constants where upstream has static properties

Two lookup tables that upstream declares as static properties are class constants here, because a
worker keeps a static property's value for its whole life and nothing writes these.

- An attribute strategy names the attribute classes it reads in `ATTRIBUTE_NAMES`, where upstream
  has `protected static array $attributeNames`. A strategy of your own that extends
  `Ipsocode\Scribe\Extracting\Strategies\PhpAttributeStrategy` declares
  `protected const array ATTRIBUTE_NAMES = [YourAttribute::class];`.
- The HTTP method colors are `Ipsocode\Scribe\Tools\WritingUtils::HTTP_METHOD_TO_CSS_COLOUR`, where
  upstream has `WritingUtils::$httpMethodToCssColour`. A published copy of the
  `components/badges/http-method` or `themes/elements/endpoint` view reads the constant.

## Which upstream release this port follows

This package follows `knuckleswtf/scribe` 5.11.0, the latest release (June 8, 2026), together with
the upstream `v5` changes that came after it up to October 23, 2026: the `scalar_config` option and
Scalar's JavaScript API, `randomElement()` for enum examples, the `str_getcsv()` escape argument
and the null-safe descriptions. It was checked against upstream on December 11, 2026.

One change upstream made after 5.11.0 is not here: its `QUERY` HTTP method badge color (upstream
pull request 1095, December 4, 2026). A `QUERY` endpoint renders with the default badge color until
it is carried across.

The `Scribe::VERSION` constant is this package's own version, not upstream's.

When a later upstream change is carried across, update the release and the date above, and remove
the change from the list of what is missing.
