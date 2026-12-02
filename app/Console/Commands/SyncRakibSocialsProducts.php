<?php

namespace App\Console\Commands;

use App\Models\LogCategory;
use App\Models\LogProduct;
use App\Services\ProductPricingService;
use App\Services\RakibSocialsApi;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SyncRakibSocialsProducts extends Command
{
    protected $signature = 'rakibsocials:sync';
    protected $description = 'Synchronize products from Rakib Socials Logs Marketplace';

    public function handle(RakibSocialsApi $api, ProductPricingService $pricing): int
    {
        $this->info('Starting Rakib Socials catalogue synchronization...');
        if (!$api->isConfigured()) {
            $this->error('Rakib Socials API key is not configured. Save it in HQ Logs Marketplace settings or set RAKIBSOCIALS_API_KEY.');
            return 1;
        }

        $categoryResult = $api->getCategories();
        if (empty($categoryResult['success'])) {
            $this->error($categoryResult['message'] ?? $categoryResult['admin_message'] ?? 'Unable to retrieve Rakib Socials categories.');
            return 1;
        }

        $categoryMap = [];
        foreach (($categoryResult['results'] ?? []) as $remoteCategory) {
            if (!is_array($remoteCategory) || !isset($remoteCategory['id']) || empty($remoteCategory['name'])) {
                continue;
            }
            $name = trim((string) $remoteCategory['name']);
            // Only map to an existing admin-managed category. Do not recreate a
            // category that an administrator has intentionally deleted.
            $category = LogCategory::query()
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])
                ->first();
            if ($category) {
                $categoryMap[(string) $remoteCategory['id']] = $category->id;
            }
        }

        $page = 1;
        $synced = 0;
        $maxPages = 500;
        while ($page <= $maxPages) {
            $result = $api->getProducts($page);
            if (empty($result['success'])) {
                $message = $result['message'] ?? $result['admin_message'] ?? 'Unable to retrieve Rakib Socials products.';
                $this->error($message);
                Log::warning('Rakib Socials product sync stopped on page ' . $page . ': ' . $message);
                return $synced > 0 ? 0 : 1;
            }

            $items = $result['results'] ?? [];
            if (empty($items)) {
                break;
            }

            foreach ($items as $item) {
                if (!is_array($item) || !isset($item['id']) || !is_numeric($item['id'])) {
                    continue;
                }
                $remoteId = (int) $item['id'];
                $price = isset($item['price']) && is_numeric($item['price']) ? (float) $item['price'] : 0.0;
                if ($price <= 0) {
                    Log::warning('Rakib Socials product skipped due to missing/invalid NGN price. Remote product ID: ' . $remoteId);
                    continue;
                }

                $stock = max(0, (int) ($item['stock'] ?? 0));
                if (array_key_exists('in_stock', $item) && !$item['in_stock']) {
                    $stock = 0;
                }
                $providerKey = 'rakibsocials:' . $remoteId;
                $categoryId = $categoryMap[(string) ($item['category_id'] ?? '')] ?? null;
                $selling = $pricing->calculateSellingPrice($price, ProductPricingService::PRODUCT_LOGS);
                $data = [
                    'type' => 'api',
                    'api_product_key' => $providerKey,
                    'api_product_id' => $remoteId,
                    'log_category_id' => $categoryId,
                    'name' => (string) ($item['name'] ?? ('Rakib Socials Product #' . $remoteId)),
                    'base_api_price' => $price,
                    'unit_price' => $price,
                    'our_price' => (float) $selling['selling_price'],
                    'in_stock' => $stock,
                ];

                $product = LogProduct::where('api_product_key', $providerKey)->first();
                if ($product) {
                    // Preserve the category selected by an administrator. Provider category
                    // mapping is only used when creating a product for the first time.
                    unset($data['log_category_id']);

                    // Keep administrator visibility choices intact during provider sync.
                    $product->update($data);
                } else {
                    $data['description'] = 'Digital product delivered after successful purchase.';
                    $data['is_active'] = true;
                    LogProduct::create($data);
                }
                $synced++;
            }
            $page++;
        }

        if ($page > $maxPages) {
            Log::warning('Rakib Socials product sync reached safety page limit (' . $maxPages . ').');
        }

        $this->info('Rakib Socials sync completed. Categories mapped: ' . count($categoryMap) . '; products synchronized: ' . $synced . '.');
        return 0;
    }
}
