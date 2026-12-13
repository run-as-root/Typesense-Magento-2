<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Test\Unit\Plugin\Catalog;

use Magento\Review\Model\ResourceModel\Review;
use Magento\Review\Model\Review as ReviewModel;
use PHPUnit\Framework\TestCase;
use RunAsRoot\TypeSense\Model\Indexer\Product\ProductChanges;
use RunAsRoot\TypeSense\Plugin\Catalog\ReviewChange;

final class ReviewChangeTest extends TestCase
{
    public function test_only_product_summaries_trigger_a_refresh(): void
    {
        $resource = $this->createStub(Review::class);
        $changes = $this->createMock(ProductChanges::class);
        $changes->expects(self::once())->method('refresh')->with([17]);
        $plugin = new ReviewChange($changes);
        foreach ([[1, 17], [2, 18], [1, null]] as [$type, $id]) {
            $review = $this->createStub(ReviewModel::class);
            $review->method('getData')->willReturnCallback(static fn (string $key) => $key === 'entity_id' ? $type : $id);
            self::assertSame($resource, $plugin->afterAggregate($resource, $resource, $review));
        }
    }
}
