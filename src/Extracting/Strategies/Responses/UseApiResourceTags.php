<?php

declare(strict_types=1);

namespace Ipsocode\Scribe\Extracting\Strategies\Responses;

use Exception;
use Hypervel\Support\Arr;
use Ipsocode\Camel\Extraction\ExtractedEndpointData;
use Ipsocode\Scribe\Extracting\DatabaseTransactionHelpers;
use Ipsocode\Scribe\Extracting\DocBlocks\DocBlockTag;
use Ipsocode\Scribe\Extracting\InstantiatesExampleModels;
use Ipsocode\Scribe\Extracting\RouteDocBlocker;
use Ipsocode\Scribe\Extracting\Shared\ApiResourceResponseTools;
use Ipsocode\Scribe\Extracting\Strategies\Strategy;
use Ipsocode\Scribe\Tools\AnnotationParser as a;
use Ipsocode\Scribe\Tools\ConsoleOutputUtils as c;
use Ipsocode\Scribe\Tools\Utils;

/**
 * Builds a response from an @apiResource or @apiResourceCollection tag.
 */
class UseApiResourceTags extends Strategy
{
    use DatabaseTransactionHelpers;
    use InstantiatesExampleModels;

    /**
     * @param array<string, mixed> $routeRules
     * @return null|array<int, array{status: int, description: string, content: false|string}>
     */
    public function __invoke(ExtractedEndpointData $endpointData, array $routeRules = []): ?array
    {
        $methodDocBlock = RouteDocBlocker::getDocBlocksFromRoute($endpointData->route)['method'];

        $tags = $methodDocBlock->getTags();
        if (empty($apiResourceTag = $this->getApiResourceTag($tags))) {
            return null;
        }

        return $this->getApiResourceResponseFromTags($apiResourceTag, $tags, $endpointData);
    }

    /**
     * Get a response from the @apiResource/@apiResourceCollection, @apiResourceModel and @apiResourceAdditional tags.
     *
     * @param DocBlockTag[] $allTags
     * @return null|array<int, array{status: int, description: string, content: false|string}>
     *
     * @throws Exception
     */
    public function getApiResourceResponseFromTags(DocBlockTag $apiResourceTag, array $allTags, ExtractedEndpointData $endpointData): ?array
    {
        [$statusCode, $description, $apiResourceClass, $isCollection, $extra] = $this->getStatusCodeAndApiResourceClass($apiResourceTag);
        [$modelClass, $factoryStates, $relations, $pagination] = $this->getClassToBeTransformedAndAttributes($allTags, $apiResourceClass, $extra);
        $additionalData = $this->getAdditionalData($allTags);

        $modelInstantiator = fn () => $this->instantiateExampleModel($modelClass, $factoryStates, $relations);

        $content = $this->inDbTransaction(fn () => ApiResourceResponseTools::fetch(
            $apiResourceClass,
            $isCollection,
            $modelInstantiator,
            $endpointData,
            $pagination,
            $additionalData,
        ));

        return [
            [
                'status' => $statusCode ?: 200,
                'description' => $description,
                'content' => $content,
            ],
        ];
    }

    // The @apiResourceModel fields @apiResource accepts too; the model tag's
    // value wins when both set one.
    /**
     * @return array<int, string>
     */
    public static function apiResourceExtraFields()
    {
        return ['states', 'with', 'paginate'];
    }

    /**
     * @return array<int, string>
     */
    public static function apiResourceAllowedFields()
    {
        return ['status', 'scenario', ...static::apiResourceExtraFields()];
    }

    /**
     * @return array<int, string>
     */
    public static function apiResourceModelAllowedFields()
    {
        return ['states', 'with', 'paginate'];
    }

    /**
     * @param DocBlockTag[] $tags
     */
    public function getApiResourceTag(array $tags): ?DocBlockTag
    {
        return Arr::first(Utils::filterDocBlockTags($tags, 'apiresource', 'apiresourcecollection'));
    }

    /**
     * @param DocBlockTag[] $tags
     * @param array<string, null|string> $extra
     * @return array{null|string, string[], string[], string[]}
     */
    protected function getClassToBeTransformedAndAttributes(array $tags, string $apiResourceClass, array $extra): array
    {
        $modelTag = Arr::first(Utils::filterDocBlockTags($tags, 'apiresourcemodel'));

        $modelClass = null;

        if ($modelTag) {
            ['content' => $modelClass, 'fields' => $fields] = a::parseIntoContentAndFields($modelTag->getContent(), static::apiResourceModelAllowedFields());
        }

        $fields = array_merge($extra, $fields ?? []);
        $states = $fields['states'] ? explode(',', $fields['states']) : [];
        $relations = $fields['with'] ? explode(',', $fields['with']) : [];
        $pagination = $fields['paginate'] ? explode(',', $fields['paginate']) : [];

        if (empty($modelClass)) {
            $modelClass = ApiResourceResponseTools::tryToInferApiResourceModel($apiResourceClass);
        }

        if (empty($modelClass)) {
            c::warn(
                <<<'WARN'
                    Couldn't detect an Eloquent API resource model from your `@apiResource`.
                    Either specify a model using the `@apiResourceModel` annotation, or add an `@mixin` annotation in your resource's docblock.
                    WARN
            );
        }

        return [$modelClass, $states, $relations, $pagination];
    }

    /**
     * @return array{int, string, string, bool, array<string, null|string>}
     */
    private function getStatusCodeAndApiResourceClass(DocBlockTag $tag): array
    {
        preg_match('/^(\d{3})?\s?([\s\S]*)$/', $tag->getContent(), $result);

        // @phpstan-ignore offsetAccess.notFound (the pattern matches any string, so both groups are set)
        $status = $result[1] ?: 0;
        $content = $result[2];

        [
            'fields' => $fields,
            'content' => $content,
        ] = a::parseIntoContentAndFields($content, static::apiResourceAllowedFields());

        $status = $fields['status'] ?: $status;
        $apiResourceClass = $content;
        $description = $fields['scenario'] ?: '';

        $isCollection = mb_strtolower($tag->getName()) === 'apiresourcecollection';

        return [
            (int) $status,
            $description,
            $apiResourceClass,
            $isCollection,
            collect($fields)->only(...static::apiResourceExtraFields())->all(),
        ];
    }

    /**
     * The @apiResourceAdditional fields, passed to the resource's additional().
     *
     * @param DocBlockTag[] $tags
     * @return array<string, string>
     */
    private function getAdditionalData(array $tags): array
    {
        $tag = Arr::first(Utils::filterDocBlockTags($tags, 'apiresourceadditional'));

        return $tag ? a::parseIntoFields($tag->getContent()) : [];
    }
}
