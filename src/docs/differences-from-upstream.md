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
