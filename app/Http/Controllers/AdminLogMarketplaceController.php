<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\LogProduct;
use App\Models\LogCategory;
use App\Models\LogOrder;
use App\Models\LogItem;
use App\Models\Setting;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;

class AdminLogMarketplaceController extends Controller
{
    public function index(Request $request)
    {
        $query = LogProduct::with('category');

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        $catParam = trim($request->input('category_id', $request->input('category', '')));
        if (!empty($catParam)) {
            if (is_numeric($catParam)) {
                $query->where('log_category_id', $catParam);
            } else {
                $cat = LogCategory::where('name', $catParam)->first();
                if (!$cat && Schema::hasColumn('log_categories', 'slug')) {
                    $cat = LogCategory::where('slug', $catParam)->first();
                }
                if ($cat) {
                    $query->where('log_category_id', $cat->id);
                }
            }
        }

        if ($request->filled('search')) {
            $query->where('name', 'like', '%' . $request->search . '%');
        }

        $products = $query
            ->orderByRaw("CASE WHEN type = 'local' THEN 0 ELSE 1 END ASC")
            ->latest()
            ->paginate(20)
            ->withQueryString();
        $categories = LogCategory::withCount('products')->orderBy('name')->get();

        $counts = [
            'all' => LogProduct::count(),
            'local' => LogProduct::where('type', 'local')->count(),
            'api' => LogProduct::where('type', 'api')->count(),
        ];

        $hotPickIds = json_decode(Setting::get('marketplace_hot_picks', '[]'), true) ?: [];
        $priorityProductIds = json_decode(Setting::get('marketplace_priority_products', '[]'), true) ?: [];
        $allActiveProducts = LogProduct::where('is_active', true)->orderBy('name')->get();

        return view('hq.logs.index', compact('products', 'categories', 'counts', 'hotPickIds', 'priorityProductIds', 'allActiveProducts'));
    }

    public function sync(Request $request)
    {
        $rakib = app(\App\Services\RakibSocialsApi::class);

        if (!$rakib->isConfigured()) {
            return redirect()->route('hq.logs.index')->with('error', 'No Logs Marketplace API is configured. Add your Rakib Socials API key first.');
        }

        try {
            $exitCode = Artisan::call('rakibsocials:sync');
            $message = trim(Artisan::output()) ?: ($exitCode === 0 ? 'Rakib Socials sync completed.' : 'Rakib Socials sync failed.');
            $status = $exitCode === 0 ? 'success' : 'error';
        } catch (\Throwable $e) {
            Log::error('Rakib Socials sync error: ' . $e->getMessage());
            $message = 'Rakib Socials sync failed. Check application logs.';
            $status = 'error';
        }

        return redirect()->route('hq.logs.index')->with($status, $message);
    }

    public function saveRakibSettings(Request $request)
    {
        $request->validate(['rakibsocials_api_key' => 'required|string|max:500']);
        $key = preg_replace('/^Bearer\s+/i', '', trim($request->input('rakibsocials_api_key')));
        Setting::set('rakibsocials_api_key', $key);

        return redirect()->route('hq.logs.index')->with('success', 'Rakib Socials API key saved successfully.');
    }

    public function updatePrice(Request $request, $id)
    {
        $request->validate([
            'our_price' => 'required|numeric|min:0'
        ]);

        $product = LogProduct::findOrFail($id);
        $product->our_price = $request->our_price;
        $product->save();

        return back()->with('success', 'Price updated successfully.');
    }

    public function toggleStatus($id)
    {
        $product = LogProduct::findOrFail($id);
        $product->is_active = !$product->is_active;
        $product->save();

        return back()->with('success', 'Product status updated.');
    }

    /**
     * Pin/unpin a product so it appears at the beginning of the public catalogue.
     * The ordered list is stored in one setting; no product or order rows are modified.
     */
    public function togglePriorityProduct(Request $request, $id)
    {
        $product = LogProduct::findOrFail($id);
        $id = (int) $product->id;
        $priorityIds = json_decode(Setting::get('marketplace_priority_products', '[]'), true) ?: [];
        $priorityIds = array_values(array_unique(array_filter(array_map('intval', (array) $priorityIds))));

        if (in_array($id, $priorityIds, true)) {
            $priorityIds = array_values(array_filter($priorityIds, fn ($value) => $value !== $id));
            $message = "Removed '{$product->name}' from priority products.";
        } else {
            if (count($priorityIds) >= 10) {
                return back()->with('error', 'You can pin up to 10 priority products. Remove one before adding another.');
            }
            if (!$product->is_active) {
                return back()->with('error', 'Enable this product before pinning it to the first page.');
            }
            $priorityIds[] = $id;
            $message = "Pinned '{$product->name}' to the top of the marketplace catalogue.";
        }

        Setting::set('marketplace_priority_products', json_encode($priorityIds));

        return back()->with('success', $message);
    }

    public function orders(Request $request)
    {
        $query = LogOrder::with('user', 'product')->latest();

        // Date range filter
        $startDate = null;
        $endDate = null;
        if ($request->filled('from_date')) {
            $startDate = \Carbon\Carbon::parse($request->from_date)->startOfDay();
            $query->where('created_at', '>=', $startDate);
        }
        if ($request->filled('to_date')) {
            $endDate = \Carbon\Carbon::parse($request->to_date)->endOfDay();
            $query->where('created_at', '<=', $endDate);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('product_name', 'like', "%{$search}%")
                  ->orWhere('external_order_id', 'like', "%{$search}%")
                  ->orWhere('id', $search)
                  ->orWhereHas('user', function ($u) use ($search) {
                      $u->where('username', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                  });
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $orders = $query->paginate(20)->withQueryString();

        // Authoritative Logs Marketplace financial summary
        $logStats = app(\App\Services\FinancialMetricsService::class)->getLogSummary($startDate, $endDate);

        return view('hq.logs.orders', compact('orders', 'logStats'));
    }

    /**
     * Recover a Rakib purchase confirmed successful at the provider.
     */
    public function recoverRakibOrder(Request $request, $id)
    {
        $validated = $request->validate(['credentials' => 'required|string|max:50000']);

        try {
            // Keep multi-line username/password details together as one account.
            // For multiple accounts, separate each account block with a blank line.
            $credentials = preg_split('/\r?\n\s*\r?\n/', trim($validated['credentials']));
            $credentials = array_values(array_filter(array_map('trim', $credentials), fn ($value) => $value !== ''));

            DB::transaction(function () use ($id, $credentials) {
                $order = LogOrder::lockForUpdate()->findOrFail($id);

                if ($order->status !== 'processing' || !str_starts_with((string) $order->api_product_key, 'rakibsocials:')) {
                    throw new \RuntimeException('Only processing Rakib orders can be recovered.');
                }
                if (count($credentials) !== (int) $order->quantity) {
                    throw new \RuntimeException('Enter exactly one credential line per purchased account. Expected ' . (int) $order->quantity . ', received ' . count($credentials) . '.');
                }

                $items = array_map(fn ($credential) => ['content' => $credential, 'details' => $credential], $credentials);
                $order->update([
                    'status' => 'completed',
                    'delivered_items' => json_encode($items, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                ]);

                $product = LogProduct::whereKey($order->log_product_id)->lockForUpdate()->first();
                if ($product) {
                    $product->decrement('in_stock', (int) $order->quantity);
                }
            });

            \App\Models\ActivityLog::log('Manually recovered confirmed Rakib Logs Marketplace order #' . $id, auth()->user());
            return back()->with('success', 'Rakib order #' . $id . ' marked completed. Credentials are saved for customer delivery; no additional wallet debit or refund was made.');
        } catch (\Throwable $e) {
            Log::warning('Rakib Logs Marketplace order recovery failed for order #' . $id . ': ' . $e->getMessage());
            return back()->with('error', $e->getMessage());
        }
    }

    public function storeCategory(Request $request)
    {
        $request->validate(['name' => 'required|string|max:255']);
        LogCategory::create(['name' => $request->name, 'is_active' => true]);
        return back()->with('success', 'Local category created successfully.');
    }

    /**
     * Delete an existing log product category safely.
     * Prevents accidental data loss by verifying assigned products before deletion.
     */
    public function bulkDeleteCategories(Request $request)
    {
        $validated = $request->validate([
            'category_ids' => 'required|array|min:1',
            'category_ids.*' => 'integer|distinct|exists:log_categories,id',
        ]);

        try {
            $categories = LogCategory::query()
                ->whereIn('id', $validated['category_ids'])
                ->withCount('products')
                ->get();

            $blocked = $categories->filter(fn ($category) => $category->products_count > 0);
            if ($blocked->isNotEmpty()) {
                $names = $blocked->pluck('name')->take(5)->implode(', ');
                return back()->with('error', 'No categories were deleted. Reassign products from these categories first: ' . $names . ($blocked->count() > 5 ? ', and others.' : '.'));
            }

            DB::transaction(function () use ($categories) {
                foreach ($categories as $category) {
                    if ($category->products()->exists()) {
                        throw new \RuntimeException('A selected category received products during deletion.');
                    }
                }
                LogCategory::whereIn('id', $categories->pluck('id'))->delete();
            });

            \App\Models\ActivityLog::log('Bulk deleted ' . $categories->count() . ' empty Logs Marketplace categories', auth()->user());
            return back()->with('success', $categories->count() . ' empty categor' . ($categories->count() === 1 ? 'y' : 'ies') . ' permanently deleted.');
        } catch (\Throwable $e) {
            Log::error('Bulk Logs Marketplace category deletion failed: ' . $e->getMessage());
            return back()->with('error', 'Could not delete the selected categories. Please try again.');
        }
    }

    public function deleteCategory(Request $request, $id)
    {
        try {
            $cat = LogCategory::findOrFail($id);
            $productCount = $cat->products()->count();

            // Safe handling when products are currently assigned to this category
            if ($productCount > 0) {
                // If administrator supplied a valid target category to reassign products to
                if ($request->filled('reassign_to') && (int)$request->reassign_to !== (int)$cat->id) {
                    $targetCategory = LogCategory::find($request->reassign_to);
                    if ($targetCategory) {
                        DB::transaction(function () use ($cat, $targetCategory) {
                            LogProduct::where('log_category_id', $cat->id)
                                ->update(['log_category_id' => $targetCategory->id]);
                            $cat->delete();
                        });

                        \App\Models\ActivityLog::log("Deleted category '{$cat->name}' and reassigned {$productCount} product(s) to '{$targetCategory->name}'", auth()->user());

                        return back()->with('success', "Category '{$cat->name}' deleted successfully. {$productCount} product(s) were safely reassigned to '{$targetCategory->name}'.");
                    }
                }

                // Default safe behavior: block deletion until products are removed or reassigned
                return back()->with('error', "Cannot delete category '{$cat->name}': it currently contains {$productCount} product(s). Please reassign or remove the products before deleting this category to prevent accidental data loss.");
            }

            // Category is empty (0 products assigned), safe to delete
            $catName = $cat->name;
            $cat->delete();

            \App\Models\ActivityLog::log("Deleted empty category '{$catName}'", auth()->user());

            return back()->with('success', "Category '{$catName}' deleted successfully.");
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return back()->with('error', 'Category not found or has already been deleted.');
        } catch (\Throwable $e) {
            Log::error("Failed to delete log category #{$id}: " . $e->getMessage());
            return back()->with('error', 'An error occurred while deleting the category. Please try again.');
        }
    }

    public function storeProduct(Request $request)
    {
        $request->validate([
            'log_category_id' => 'nullable|exists:log_categories,id',
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'icon' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg,webp|max:2048',
            'our_price' => 'required|numeric|min:0'
        ]);

        $iconPath = null;
        if ($request->hasFile('icon')) {
            $file = $request->file('icon');
            $path = $file->store('log_icons', 'public');
            $iconPath = '/storage/' . $path;
        }

        LogProduct::create([
            'type' => 'local',
            'log_category_id' => $request->log_category_id,
            'name' => $request->name,
            'description' => $request->description,
            'icon' => $iconPath,
            'base_api_price' => 0,
            'unit_price' => $request->our_price,
            'our_price' => $request->our_price,
            'is_active' => true,
            'in_stock' => 0,
        ]);

        return redirect()->route('hq.logs.index')->with('success', 'Local product created successfully.');
    }

    public function showProductRedirect($id)
    {
        return redirect()->route('hq.logs.index');
    }

    public function updateProduct(Request $request, $id)
    {
        try {
            // Auto-heal missing icon column if migration was not yet run on live database
            if (Schema::hasTable('log_products') && !Schema::hasColumn('log_products', 'icon')) {
                try {
                    Schema::table('log_products', function ($table) {
                        $table->string('icon')->nullable()->after('description');
                    });
                } catch (\Throwable $ignored) {}
            }

            $request->validate([
                'log_category_id' => 'nullable',
                'name' => 'required|string|max:255',
                'description' => 'nullable|string',
                'icon' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg,webp|max:2048',
                'our_price' => 'required|numeric|min:0'
            ]);

            $product = LogProduct::findOrFail($id);

            $hasIconColumn = Schema::hasColumn('log_products', 'icon');
            $iconPath = $hasIconColumn ? $product->icon : null;

            if ($request->boolean('remove_icon')) {
                if ($iconPath && str_starts_with($iconPath, '/storage/')) {
                    Storage::disk('public')->delete(str_replace('/storage/', '', $iconPath));
                }
                $iconPath = null;
            }

            if ($request->hasFile('icon')) {
                if ($iconPath && str_starts_with($iconPath, '/storage/')) {
                    Storage::disk('public')->delete(str_replace('/storage/', '', $iconPath));
                }
                $file = $request->file('icon');
                $path = $file->store('log_icons', 'public');
                $iconPath = '/storage/' . $path;
            }

            $updateData = [
                'name' => $request->name,
                'description' => $request->description,
                'unit_price' => $request->our_price,
                'our_price' => $request->our_price,
            ];

            // Safely resolve category ID
            if ($request->filled('log_category_id')) {
                if (LogCategory::where('id', $request->log_category_id)->exists()) {
                    $updateData['log_category_id'] = $request->log_category_id;
                } else {
                    $updateData['log_category_id'] = null;
                }
            } else {
                $updateData['log_category_id'] = null;
            }

            if ($hasIconColumn) {
                $updateData['icon'] = $iconPath;
            }

            $product->update($updateData);

            return redirect()->route('hq.logs.index')->with('success', "Product #{$product->id} ('{$product->name}') updated successfully.");
        } catch (\Illuminate\Validation\ValidationException $e) {
            Log::warning("Update Log Product Validation Error: " . json_encode($e->validator->errors()->all()));
            return redirect()->route('hq.logs.index')->withErrors($e->validator)->withInput()->with('error', 'Validation error: ' . implode(', ', $e->validator->errors()->all()));
        } catch (\Throwable $e) {
            Log::error("Update Log Product Error: " . $e->getMessage() . " at " . $e->getFile() . ":" . $e->getLine());
            return redirect()->route('hq.logs.index')->with('error', 'Could not update product: ' . $e->getMessage());
        }
    }

    public function deleteProduct($id)
    {
        try {
            $prod = LogProduct::findOrFail($id);

            // Nullify order references so foreign key constraints don't block deletion
            LogOrder::where('log_product_id', $prod->id)->update(['log_product_id' => null]);

            if (Schema::hasColumn('log_products', 'icon') && $prod->icon && str_starts_with($prod->icon, '/storage/')) {
                Storage::disk('public')->delete(str_replace('/storage/', '', $prod->icon));
            }

            foreach ($prod->items as $item) {
                if ($item->file_path) {
                    $cleanPath = str_replace('/storage/', '', $item->file_path);
                    Storage::disk('public')->delete($cleanPath);
                }
                $item->delete();
            }
            $prod->delete();
            return redirect()->route('hq.logs.index')->with('success', 'Product and its inventory deleted successfully.');
        } catch (\Throwable $e) {
            Log::error("Delete Log Product Error: " . $e->getMessage());
            return redirect()->route('hq.logs.index')->with('error', 'Could not delete product: ' . $e->getMessage());
        }
    }

    public function stock($id)
    {
        $product = LogProduct::where('type', 'local')->findOrFail($id);
        $items = LogItem::where('log_product_id', $product->id)->latest()->paginate(50);
        return view('hq.logs.stock', compact('product', 'items'));
    }

    public function addStock(Request $request, $id)
    {
        $product = LogProduct::findOrFail($id);

        $createdCount = 0;

        try {
            DB::beginTransaction();

            // 1. If multiple accounts array submitted (from continuous '+' rows)
            if ($request->has('accounts') && is_array($request->accounts)) {
                foreach ($request->accounts as $index => $accData) {
                    $content = trim($accData['content'] ?? '');
                    if (empty($content)) {
                        continue;
                    }

                    $filePath = null;
                    $fileName = null;

                    if ($request->hasFile("accounts.{$index}.attachment")) {
                        $file = $request->file("accounts.{$index}.attachment");
                        $fileName = $file->getClientOriginalName();
                        $path = $file->store('log_attachments', 'public');
                        $filePath = '/storage/' . $path;
                    }

                    LogItem::create([
                        'log_product_id' => $product->id,
                        'content' => $content,
                        'file_path' => $filePath,
                        'file_name' => $fileName,
                        'is_sold' => false,
                    ]);

                    $createdCount++;
                }
            } elseif ($request->filled('content')) {
                // 2. Single account submission
                $filePath = null;
                $fileName = null;

                if ($request->hasFile('attachment')) {
                    $file = $request->file('attachment');
                    $fileName = $file->getClientOriginalName();
                    $path = $file->store('log_attachments', 'public');
                    $filePath = '/storage/' . $path;
                }

                LogItem::create([
                    'log_product_id' => $product->id,
                    'content' => trim($request->input('content')),
                    'file_path' => $filePath,
                    'file_name' => $fileName,
                    'is_sold' => false,
                ]);

                $createdCount++;
            }

            if ($createdCount === 0) {
                DB::rollBack();
                return back()->with('error', 'Please provide account details for at least one account.');
            }

            // Recalculate total available stock
            $product->in_stock = LogItem::where('log_product_id', $product->id)->where('is_sold', false)->count();
            $product->save();

            DB::commit();

            $msg = $createdCount === 1 ? '1 account successfully added to stock.' : "{$createdCount} accounts successfully added to stock!";
            return back()->with('success', $msg);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error("Add Stock Error: " . $e->getMessage());
            return back()->with('error', 'Failed to add accounts to stock: ' . $e->getMessage());
        }
    }

    public function updateStockItem(Request $request, $id)
    {
        $request->validate([
            'content' => 'required|string',
            'attachment' => 'nullable|file|max:25600|mimes:jpeg,png,jpg,pdf,txt,zip,doc,docx',
            'remove_attachment' => 'nullable'
        ]);

        $item = LogItem::findOrFail($id);

        if ($request->has('remove_attachment') && $item->file_path) {
            $cleanPath = str_replace('/storage/', '', $item->file_path);
            Storage::disk('public')->delete($cleanPath);
            $item->file_path = null;
            $item->file_name = null;
        }

        if ($request->hasFile('attachment')) {
            if ($item->file_path) {
                $cleanPath = str_replace('/storage/', '', $item->file_path);
                Storage::disk('public')->delete($cleanPath);
            }
            $file = $request->file('attachment');
            $item->file_name = $file->getClientOriginalName();
            $path = $file->store('log_attachments', 'public');
            $item->file_path = '/storage/' . $path;
        }

        $item->content = trim($request->input('content'));
        $item->save();

        return back()->with('success', 'Account credentials updated successfully.');
    }

    public function deleteStockItem($id)
    {
        $item = LogItem::findOrFail($id);
        $product = $item->product;

        if ($item->file_path) {
            $cleanPath = str_replace('/storage/', '', $item->file_path);
            Storage::disk('public')->delete($cleanPath);
        }

        $item->delete();

        if ($product) {
            $product->in_stock = LogItem::where('log_product_id', $product->id)->where('is_sold', false)->count();
            $product->save();
        }

        return back()->with('success', 'Account item removed from inventory.');
    }

    /**
     * Show Logs Marketplace Pricing & Markup Settings
     */
    public function pricing(\App\Services\ProductPricingService $pricingService)
    {
        $settings = $pricingService->getPricingSettings(\App\Services\ProductPricingService::PRODUCT_LOGS);

        $globalProductInstructions = Setting::get('global_log_product_instructions', '');

        $counts = [
            'all'   => LogProduct::count(),
            'local' => LogProduct::where('type', 'local')->count(),
            'api'   => LogProduct::where('type', 'api')->count(),
        ];

        return view('hq.logs.pricing', compact(
            'settings',
            'counts',
            'globalProductInstructions'
        ));
    }

    /**
     * Update Logs Marketplace Pricing & Markup Settings
     */
    public function updatePricing(Request $request, \App\Services\ProductPricingService $pricingService)
    {
        $request->validate([
            'fix_rate'           => 'required|numeric|min:0.0001',
            'currency'           => 'required|string|in:USD,NGN',
            'pricing_mode'       => 'required|string|in:percentage,fixed,combined,fixed_per_k',
            'percentage_markup'  => 'required|numeric|min:0|max:5000',
            'fixed_markup'       => 'required|numeric|min:0',
            'min_selling_price'  => 'nullable|numeric|min:0',
            'min_profit'         => 'nullable|numeric|min:0',
            'rounding_rule'      => 'required|string|in:2_decimal,whole_naira,nearest_10',
            'global_product_instructions' => 'nullable|string|max:10000',
        ]);

        Setting::set('global_log_product_instructions', trim((string) $request->input('global_product_instructions', '')));

        $pricingService->updatePricingSettings(
            \App\Services\ProductPricingService::PRODUCT_LOGS,
            $request->all(),
            auth()->user()
        );

        return redirect()->route('hq.logs.pricing')
            ->with('success', 'Pricing & markup settings for Logs Marketplace saved successfully.');
    }

    /**
     * Toggle a product in/out of HOT PICKS
     */
    public function toggleHotPick(Request $request, $id)
    {
        $product = LogProduct::findOrFail($id);
        $hotPickIds = json_decode(Setting::get('marketplace_hot_picks', '[]'), true) ?: [];
        $id = (int)$id;

        if (in_array($id, $hotPickIds)) {
            $hotPickIds = array_values(array_filter($hotPickIds, fn($val) => (int)$val !== $id));
            if (Schema::hasColumn('log_products', 'is_hot')) {
                $product->update(['is_hot' => false, 'hot_order' => 0]);
            }
            $isHot = false;
            $msg = "Removed '{$product->name}' from HOT PICKS.";
        } else {
            $hotPickIds[] = $id;
            if (Schema::hasColumn('log_products', 'is_hot')) {
                $product->update(['is_hot' => true, 'hot_order' => count($hotPickIds)]);
            }
            $isHot = true;
            $msg = "Added '{$product->name}' to HOT PICKS.";
        }

        Setting::set('marketplace_hot_picks', json_encode(array_values(array_unique($hotPickIds))));

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'is_hot' => $isHot,
                'message' => $msg,
                'hot_pick_ids' => $hotPickIds,
            ]);
        }

        return back()->with('success', $msg);
    }

    /**
     * Update the entire HOT PICKS selection and ordering
     */
    public function updateHotPicks(Request $request)
    {
        $request->validate([
            'product_ids'   => 'nullable|array',
            'product_ids.*' => 'integer|exists:log_products,id',
        ]);

        $rawIds = $request->input('product_ids', []);
        $orderedIds = array_values(array_unique(array_map('intval', (array)$rawIds)));

        Setting::set('marketplace_hot_picks', json_encode($orderedIds));

        if (Schema::hasColumn('log_products', 'is_hot')) {
            LogProduct::query()->update(['is_hot' => false, 'hot_order' => 0]);
            foreach ($orderedIds as $index => $pid) {
                LogProduct::where('id', $pid)->update([
                    'is_hot' => true,
                    'hot_order' => $index + 1,
                ]);
            }
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'HOT PICKS updated successfully.',
                'hot_picks' => $orderedIds,
            ]);
        }

        return back()->with('success', 'HOT PICKS updated successfully.');
    }

    /**
     * Move a HOT PICK product up or down in display order
     */
    public function reorderHotPicks(Request $request)
    {
        $request->validate([
            'id' => 'required|integer',
            'direction' => 'required|string|in:up,down',
        ]);

        $id = (int)$request->id;
        $direction = $request->direction;
        $hotPickIds = json_decode(Setting::get('marketplace_hot_picks', '[]'), true) ?: [];

        $index = array_search($id, $hotPickIds);
        if ($index !== false) {
            if ($direction === 'up' && $index > 0) {
                $temp = $hotPickIds[$index - 1];
                $hotPickIds[$index - 1] = $hotPickIds[$index];
                $hotPickIds[$index] = $temp;
            } elseif ($direction === 'down' && $index < count($hotPickIds) - 1) {
                $temp = $hotPickIds[$index + 1];
                $hotPickIds[$index + 1] = $hotPickIds[$index];
                $hotPickIds[$index] = $temp;
            }

            $hotPickIds = array_values($hotPickIds);
            Setting::set('marketplace_hot_picks', json_encode($hotPickIds));

            if (Schema::hasColumn('log_products', 'is_hot')) {
                foreach ($hotPickIds as $idx => $pid) {
                    LogProduct::where('id', $pid)->update(['hot_order' => $idx + 1]);
                }
            }
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'HOT PICKS reordered successfully.',
                'hot_picks' => $hotPickIds,
            ]);
        }

        return back()->with('success', 'HOT PICKS order updated.');
    }
}

