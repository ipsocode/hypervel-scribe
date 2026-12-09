<?php

declare(strict_types=1);

namespace Ipsocode\Scribe\Tests\Unit\Extracting\Strategies;

use Ipsocode\Camel\Extraction\ExtractedEndpointData;
use Ipsocode\Scribe\Attributes\Header;
use Ipsocode\Scribe\Attributes\QueryParam;
use Ipsocode\Scribe\Extracting\Strategies\PhpAttributeStrategy;
use Ipsocode\Scribe\Tests\Unit\TestCase;
use Ipsocode\Scribe\Tools\DocumentationConfig;
use PHPUnit\Framework\Attributes\Test;
use ReflectionFunction;

class PhpAttributeStrategyTest extends TestCase
{
    #[Test]
    public function aSubclassReadsOnlyTheAttributesItsConstantNames(): void
    {
        $strategy = new class(new DocumentationConfig([])) extends PhpAttributeStrategy {
            protected const array ATTRIBUTE_NAMES = [Header::class];

            /**
             * @return array{array<object>, array<object>, array<object>}
             */
            public function attributesOf(ReflectionFunction $function): array
            {
                return $this->getAttributes($function);
            }

            protected function extractFromAttributes(
                ExtractedEndpointData $endpointData,
                array $attributesOnMethod,
                array $attributesOnFormRequest = [],
                array $attributesOnController = [],
            ): ?array {
                return null;
            }
        };

        $endpoint = #[Header('X-Tenant', 'acme')] #[QueryParam('page')] static fn (): null => null;
        [$onMethod, $onFormRequest, $onController] = $strategy->attributesOf(new ReflectionFunction($endpoint));

        $this->assertCount(1, $onMethod);
        $this->assertInstanceOf(Header::class, $onMethod[0]);
        $this->assertSame('X-Tenant', $onMethod[0]->name);
        $this->assertSame([], $onFormRequest);
        $this->assertSame([], $onController);
    }
}
