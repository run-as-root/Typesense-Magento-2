<?php

declare(strict_types=1);

namespace RunAsRoot\TypeSense\Ui\Component\Form\DataProvider;

use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Ui\DataProvider\AbstractDataProvider;
use RunAsRoot\TypeSense\Model\Merchandising\QueryMerchandising;
use RunAsRoot\TypeSense\Model\ResourceModel\QueryMerchandising\CollectionFactory;

class QueryMerchandiserFormDataProvider extends AbstractDataProvider
{
    /** @var array<int, array<string, mixed>> */
    private array $loadedData = [];

    public function __construct(
        string $name,
        string $primaryFieldName,
        string $requestFieldName,
        private readonly CollectionFactory $collectionFactory,
        private readonly ProductCollectionFactory $products,
        array $meta = [],
        array $data = [],
    ) {
        parent::__construct($name, $primaryFieldName, $requestFieldName, $meta, $data);
        $this->collection = $this->collectionFactory->create();
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getData(): array
    {
        if (!empty($this->loadedData)) {
            return $this->loadedData;
        }

        if (!$this->getCollection()->isLoaded()) {
            $this->getCollection()->load();
        }

        /** @var QueryMerchandising $item */
        foreach ($this->getCollection()->getItems() as $item) {
            $itemData = $item->getData();
            $includes = $item->getIncludes();
            $excludes = $item->getExcludes();
            $ids = array_column([...$includes, ...$excludes], 'id');
            $labels = [];
            if ($ids !== []) {
                $products = $this->products->create();
                $products->setStoreId($item->getStoreId());
                $products->addIdFilter($ids)->addAttributeToSelect('name');
                foreach ($products as $product) {
                    $labels[$product->getId()] = ['name' => $product->getName(), 'sku' => $product->getSku()];
                }
            }

            // Labels are for display only. The widget submits the IDs and pin positions.
            $describe = static fn (array $row): array => $row + ($labels[$row['id'] ?? ''] ?? []);
            $itemData['includes'] = json_encode(array_map($describe, $includes), JSON_THROW_ON_ERROR);
            $itemData['excludes'] = json_encode(array_map($describe, $excludes), JSON_THROW_ON_ERROR);

            if (!empty($itemData['banner_config']) && is_string($itemData['banner_config'])) {
                $decoded = json_decode($itemData['banner_config'], true);
                $itemData['banner_config'] = is_array($decoded) ? json_encode($decoded, JSON_PRETTY_PRINT) : '{}';
            } else {
                $itemData['banner_config'] = '{}';
            }

            $id = (int) $item->getId();
            $this->loadedData[$id] = $itemData;
        }

        return $this->loadedData;
    }
}
