<?php

namespace Database\Seeders;

use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Support\CatalogCache;
use Illuminate\Database\Seeder;

class FacetedCatalogSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Two distinct EAV categories ("Laptops" with RAM/Processor and "T-Shirts" with Size/Fabric)
        $laptops = Category::updateOrCreate(
            ['slug' => 'laptops'],
            ['name' => 'Laptops', 'description' => 'Performance creator and gaming laptops.', 'is_active' => true, 'sort_order' => 10]
        );
        $tshirts = Category::updateOrCreate(
            ['slug' => 't-shirts'],
            ['name' => 'T-Shirts', 'description' => 'Heavyweight graphic and collector apparel.', 'is_active' => true, 'sort_order' => 11]
        );

        // Brands
        $asus = Brand::updateOrCreate(['slug' => 'asus'], ['name' => 'ASUS', 'is_active' => true, 'sort_order' => 1]);
        $lenovo = Brand::updateOrCreate(['slug' => 'lenovo'], ['name' => 'Lenovo', 'is_active' => true, 'sort_order' => 2]);
        $apple = Brand::updateOrCreate(['slug' => 'apple'], ['name' => 'Apple', 'is_active' => true, 'sort_order' => 3]);
        $uniqlo = Brand::updateOrCreate(['slug' => 'uniqlo'], ['name' => 'Uniqlo', 'is_active' => true, 'sort_order' => 4]);
        $nike = Brand::updateOrCreate(['slug' => 'nike'], ['name' => 'Nike', 'is_active' => true, 'sort_order' => 5]);

        // Laptop Attributes: RAM, Processor
        $ramAttr = Attribute::updateOrCreate(['slug' => 'ram'], ['name' => 'RAM', 'type' => 'checkbox', 'sort_order' => 1]);
        $ram8 = AttributeValue::updateOrCreate(['attribute_id' => $ramAttr->id, 'slug' => '8gb'], ['value' => '8GB', 'sort_order' => 1]);
        $ram16 = AttributeValue::updateOrCreate(['attribute_id' => $ramAttr->id, 'slug' => '16gb'], ['value' => '16GB', 'sort_order' => 2]);
        $ram32 = AttributeValue::updateOrCreate(['attribute_id' => $ramAttr->id, 'slug' => '32gb'], ['value' => '32GB', 'sort_order' => 3]);

        $cpuAttr = Attribute::updateOrCreate(['slug' => 'processor'], ['name' => 'Processor', 'type' => 'checkbox', 'sort_order' => 2]);
        $cpuRyzen = AttributeValue::updateOrCreate(['attribute_id' => $cpuAttr->id, 'slug' => 'ryzen-7'], ['value' => 'Ryzen 7', 'sort_order' => 1]);
        $cpuI7 = AttributeValue::updateOrCreate(['attribute_id' => $cpuAttr->id, 'slug' => 'core-i7'], ['value' => 'Core i7', 'sort_order' => 2]);
        $cpuM3 = AttributeValue::updateOrCreate(['attribute_id' => $cpuAttr->id, 'slug' => 'm3-pro'], ['value' => 'M3 Pro', 'sort_order' => 3]);

        // T-Shirt Attributes: Size, Fabric
        $sizeAttr = Attribute::updateOrCreate(['slug' => 'size'], ['name' => 'Size', 'type' => 'checkbox', 'sort_order' => 3]);
        $sizeM = AttributeValue::updateOrCreate(['attribute_id' => $sizeAttr->id, 'slug' => 'm'], ['value' => 'M', 'sort_order' => 1]);
        $sizeL = AttributeValue::updateOrCreate(['attribute_id' => $sizeAttr->id, 'slug' => 'l'], ['value' => 'L', 'sort_order' => 2]);
        $sizeXL = AttributeValue::updateOrCreate(['attribute_id' => $sizeAttr->id, 'slug' => 'xl'], ['value' => 'XL', 'sort_order' => 3]);

        $fabricAttr = Attribute::updateOrCreate(['slug' => 'fabric'], ['name' => 'Fabric', 'type' => 'checkbox', 'sort_order' => 4]);
        $fabricCotton = AttributeValue::updateOrCreate(['attribute_id' => $fabricAttr->id, 'slug' => 'cotton'], ['value' => 'Cotton', 'sort_order' => 1]);
        $fabricBlend = AttributeValue::updateOrCreate(['attribute_id' => $fabricAttr->id, 'slug' => 'linen-blend'], ['value' => 'Linen Blend', 'sort_order' => 2]);

        $laptopItems = [
            [
                'slug' => 'asus-rog-zephyrus-16',
                'name' => 'ASUS ROG Zephyrus G16',
                'brand_id' => $asus->id,
                'price' => 1599.00,
                'values' => [$ram16->id, $cpuRyzen->id],
            ],
            [
                'slug' => 'asus-vivobook-s14',
                'name' => 'ASUS Vivobook S14',
                'brand_id' => $asus->id,
                'price' => 849.00,
                'values' => [$ram8->id, $cpuI7->id],
            ],
            [
                'slug' => 'lenovo-legion-slim-7',
                'name' => 'Lenovo Legion Slim 7',
                'brand_id' => $lenovo->id,
                'price' => 1399.00,
                'values' => [$ram16->id, $cpuI7->id],
            ],
            [
                'slug' => 'apple-macbook-pro-14-m3',
                'name' => 'MacBook Pro 14 M3 Pro',
                'brand_id' => $apple->id,
                'price' => 1999.00,
                'values' => [$ram32->id, $cpuM3->id],
            ],
        ];

        foreach ($laptopItems as $idx => $item) {
            $p = Product::updateOrCreate(
                ['slug' => $item['slug']],
                [
                    'name' => $item['name'],
                    'category_id' => $laptops->id,
                    'brand_id' => $item['brand_id'],
                    'price' => $item['price'],
                    'sku' => 'LAP-' . strtoupper(substr(md5($item['slug']), 0, 6)),
                    'short_description' => "{$item['name']} studio edition laptop.",
                    'description' => "<p>{$item['name']} performance workstation.</p>",
                    'stock_qty' => 10,
                    'is_active' => true,
                    'sort_order' => 100 + $idx,
                ]
            );
            $p->attributeValues()->sync($item['values']);
        }

        $tshirtItems = [
            [
                'slug' => 'uniqlo-heavyweight-tee-m',
                'name' => 'Uniqlo Heavyweight Collector Tee M',
                'brand_id' => $uniqlo->id,
                'price' => 29.00,
                'values' => [$sizeM->id, $fabricCotton->id],
            ],
            [
                'slug' => 'nike-studio-oversized-xl',
                'name' => 'Nike Studio Oversized Tee XL',
                'brand_id' => $nike->id,
                'price' => 45.00,
                'values' => [$sizeXL->id, $fabricCotton->id],
            ],
            [
                'slug' => 'uniqlo-air-linen-l',
                'name' => 'Uniqlo Air Linen Tee L',
                'brand_id' => $uniqlo->id,
                'price' => 35.00,
                'values' => [$sizeL->id, $fabricBlend->id],
            ],
        ];

        foreach ($tshirtItems as $idx => $item) {
            $p = Product::updateOrCreate(
                ['slug' => $item['slug']],
                [
                    'name' => $item['name'],
                    'category_id' => $tshirts->id,
                    'brand_id' => $item['brand_id'],
                    'price' => $item['price'],
                    'sku' => 'TEE-' . strtoupper(substr(md5($item['slug']), 0, 6)),
                    'short_description' => "{$item['name']} collector tee.",
                    'description' => "<p>{$item['name']} breathable fabric.</p>",
                    'stock_qty' => 20,
                    'is_active' => true,
                    'sort_order' => 110 + $idx,
                ]
            );
            $p->attributeValues()->sync($item['values']);
        }

        CatalogCache::bump();
    }
}
