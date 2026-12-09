@component('scribe::components.badges.base', [
    'colour' => \Ipsocode\Scribe\Tools\WritingUtils::HTTP_METHOD_TO_CSS_COLOUR[$method],
    'text' => $method,
    ])
@endcomponent
