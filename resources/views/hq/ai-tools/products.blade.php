@extends('layouts.app')

@section('header_title', 'AI TOOLS — Manage Products')

@section('content')
<div class="container-fluid px-4 py-3">

    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
        <div>
            <h4 class="fw-bold mb-0"><i class="fa-solid fa-box me-2 text-primary"></i>AI TOOLS — Products</h4>
            <p class="text-muted small mb-0">Activate/deactivate products, set custom pricing and categories</p>
        </div>
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <div class="form-check form-switch d-inline-flex align-items-center mb-0 bg-body-tertiary px-3 py-1 rounded-pill border">
                <input class="form-check-input me-2 mt-0" type="checkbox" role="switch" id="autoSyncSwitch" checked onchange="toggleAutoSync(this.checked)">
                <label class="form-check-label small fw-semibold d-flex align-items-center" for="autoSyncSwitch" id="autoSyncLabel">
                    <span class="badge rounded-pill bg-success me-1 p-1" style="font-size:0.45rem;">●</span>
                    Auto-Sync (10s)
                    <span class="spinner-border spinner-border-sm text-primary ms-1 d-none" id="autoSyncSpinner" style="width:0.75rem;height:0.75rem;"></span>
                </label>
            </div>
            <button class="btn btn-primary btn-sm" onclick="syncProducts()">
                <i class="fa fa-sync me-1"></i>Sync Now
            </button>
        </div>
    </div>

    @if(session('success'))
        <div class="alert alert-success alert-dismissible fade show">{{ session('success') }}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
    @endif
    @if(session('error'))
        <div class="alert alert-danger alert-dismissible fade show">{{ session('error') }}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
    @endif

    {{-- Filter bar --}}
    <form method="GET" class="d-flex flex-wrap gap-2 mb-4 align-items-center">
        <input type="text" name="search" value="{{ request('search') }}" placeholder="Search products..." class="form-control form-control-sm" style="max-width:220px;">
        <select name="status" class="form-select form-select-sm" style="max-width:150px;">
            <option value="">All Status</option>
            <option value="active"   {{ request('status')=='active' ? 'selected' : '' }}>Active</option>
            <option value="inactive" {{ request('status')=='inactive' ? 'selected' : '' }}>Inactive</option>
        </select>
        <button class="btn btn-primary btn-sm">Filter</button>
        @if(request()->hasAny(['search','status']))
            <a href="{{ route('hq.ai-tools.products') }}" class="btn btn-outline-secondary btn-sm">Clear</a>
        @endif
    </form>

    <div id="admin-ai-product-results" aria-live="polite" aria-busy="false">
    <div class="card border-0 shadow-sm">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover mb-0 small">
                    <thead style="background:var(--bg-muted,#f8fafc);">
                        <tr>
                            <th class="px-3 py-2">Product Name</th>
                            <th class="py-2">Provider ID</th>
                            <th class="py-2">Category</th>
                            <th class="py-2">Provider Cost</th>
                            <th class="py-2">Stock</th>
                            <th class="py-2">Active</th>
                            <th class="py-2">Featured</th>
                            <th class="py-2">Last Sync</th>
                            <th class="py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($products as $product)
                        <tr id="row-{{ $product->id }}">
                            <td class="px-3 fw-semibold">{{ \Illuminate\Support\Str::limit($product->name, 35) }}</td>
                            <td class="font-monospace text-muted">{{ $product->provider_product_id }}</td>
                            <td>{{ $product->category->name ?? '—' }}</td>
                            <td>${{ number_format((float) $product->price_usdt, 4) }} {{ strtoupper($product->currency ?: 'USDT') }}</td>
                            <td>
                                @if($product->fulfillment === 'on_demand')
                                    <span class="badge bg-info bg-opacity-15 text-info">On-demand</span>
                                @else
                                    <span class="{{ $product->in_stock ? 'text-success' : 'text-danger' }}">
                                        {{ $product->stock ?? ($product->in_stock ? '✓' : '✗') }}
                                    </span>
                                @endif
                            </td>
                            <td>
                                <div class="form-check form-switch mb-0">
                                    <input class="form-check-input" type="checkbox" role="switch"
                                        {{ $product->is_active ? 'checked' : '' }}
                                        onchange="toggleProduct({{ $product->id }}, 'is_active', this.checked)">
                                </div>
                            </td>
                            <td>
                                <div class="form-check form-switch mb-0">
                                    <input class="form-check-input" type="checkbox" role="switch"
                                        {{ $product->is_featured ? 'checked' : '' }}
                                        onchange="toggleProduct({{ $product->id }}, 'is_featured', this.checked)">
                                </div>
                            </td>
                            <td class="text-muted">{{ $product->last_synced_at ? \Carbon\Carbon::parse($product->last_synced_at)->diffForHumans() : 'Never' }}</td>
                            <td>
                                <button class="btn btn-xs btn-outline-secondary btn-edit-product" style="font-size:0.72rem;padding:2px 8px;"
                                    data-id="{{ $product->id }}"
                                    data-name="{{ $product->name }}"
                                    data-description="{{ $product->description }}"
                                    data-category-id="{{ $product->category_id ?? '' }}"
                                    data-markup-pct="{{ $product->custom_markup_percentage ?? 0 }}"
                                    data-markup-fixed="{{ $product->custom_markup_fixed ?? 0 }}"
                                    data-sort-order="{{ $product->sort_order ?? 0 }}">
                                    Edit
                                </button>
                            </td>
                        </tr>
                        @empty
                        <tr><td colspan="9" class="text-center py-4 text-muted">No products found. Use "Sync from Provider" to import products.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    @if($products->hasPages())
    <div class="d-flex justify-content-center mt-4">{{ $products->links() }}</div>
    @endif
    </div>
</div>

{{-- Edit Product Modal --}}
<div class="modal fade" id="editModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold">Edit Product</h5>
                <button class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted small" id="editProductName"></p>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Product Description</label>
                    <textarea class="form-control form-control-sm" id="editDescription" rows="4" maxlength="5000" placeholder="Add customer-facing product details..."></textarea>
                    <div class="form-text">This description is managed by you and will be retained during Alaric catalogue syncs.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Category</label>
                    <select class="form-select form-select-sm" id="editCategory">
                        <option value="">— Uncategorised —</option>
                        @foreach($categories as $cat)
                            <option value="{{ $cat->id }}">{{ $cat->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col">
                        <label class="form-label small fw-semibold">Custom Markup %</label>
                        <input type="number" id="editMarkupPct" class="form-control form-control-sm" step="0.01" min="0">
                    </div>
                    <div class="col">
                        <label class="form-label small fw-semibold">Custom Markup ₦</label>
                        <input type="number" id="editMarkupFixed" class="form-control form-control-sm" step="0.01" min="0">
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Sort Order</label>
                    <input type="number" id="editSortOrder" class="form-control form-control-sm" min="0">
                </div>
                <p class="text-muted small">Leave custom markup at 0 to use the global AI TOOLS markup setting.</p>
            </div>
            <div class="modal-footer">
                <button class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button class="btn btn-primary btn-sm" onclick="saveEdit()">Save Changes</button>
            </div>
        </div>
    </div>
</div>

{{-- Sync Toast --}}
<div class="toast-container position-fixed bottom-0 end-0 p-3">
    <div id="syncToast" class="toast"><div class="toast-header"><strong class="me-auto">Sync</strong><button class="btn-close" data-bs-dismiss="toast"></button></div><div class="toast-body" id="syncToastBody"></div></div>
</div>
@endsection

@push('scripts')
<script>
var editingId = null;

function openEdit(id, name, description, catId, markupPct, markupFixed, sortOrder) {
    editingId = id;
    document.getElementById('editProductName').textContent = name;
    document.getElementById('editDescription').value = description || '';
    document.getElementById('editCategory').value    = catId || '';
    document.getElementById('editMarkupPct').value   = markupPct || 0;
    document.getElementById('editMarkupFixed').value = markupFixed || 0;
    document.getElementById('editSortOrder').value   = sortOrder || 0;
    new bootstrap.Modal(document.getElementById('editModal')).show();
}

function saveEdit() {
    if (!editingId) return;
    var data = {
        description:              document.getElementById('editDescription').value,
        category_id:              document.getElementById('editCategory').value || null,
        custom_markup_percentage: document.getElementById('editMarkupPct').value,
        custom_markup_fixed:      document.getElementById('editMarkupFixed').value,
        sort_order:               document.getElementById('editSortOrder').value,
        _method: 'PATCH'
    };
    fetch('/hq/ai-tools/products/' + editingId, {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content, 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify(data)
    }).then(r => r.json()).then(d => {
        if (d.success) { bootstrap.Modal.getInstance(document.getElementById('editModal')).hide(); location.reload(); }
        else alert(d.message || 'Update failed.');
    }).catch(() => alert('Request failed.'));
}

function toggleProduct(id, field, value) {
    var data = { _method: 'PATCH' };
    data[field] = value ? 1 : 0;
    fetch('/hq/ai-tools/products/' + id, {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content, 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify(data)
    }).then(r => r.json()).then(d => { if (!d.success) { alert(d.message || 'Update failed.'); location.reload(); } })
    .catch(() => location.reload());
}

function syncProducts() {
    if (!confirm('Sync products from provider?')) return;
    fetch('{{ route("hq.ai-tools.sync") }}', {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content, 'Accept': 'application/json' }
    }).then(r => r.json()).then(d => {
        document.getElementById('syncToastBody').textContent = d.message || (d.success ? 'Sync complete.' : 'Sync failed.');
        new bootstrap.Toast(document.getElementById('syncToast')).show();
        if (d.success) setTimeout(() => location.reload(), 1500);
    }).catch(() => alert('Sync failed.'));
}

var autoSyncInterval = null;
var isAutoSyncing = false;

function startAutoSync() {
    if (autoSyncInterval) clearInterval(autoSyncInterval);
    autoSyncInterval = setInterval(function() {
        if (isAutoSyncing) return;
        isAutoSyncing = true;
        var spinner = document.getElementById('autoSyncSpinner');
        if (spinner) spinner.classList.remove('d-none');

        fetch('{{ route("hq.ai-tools.sync") }}', {
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
                'Accept': 'application/json'
            }
        }).then(r => r.json()).then(d => {
            isAutoSyncing = false;
            if (spinner) spinner.classList.add('d-none');
            var label = document.getElementById('autoSyncLabel');
            if (label && d.success) {
                var now = new Date();
                var timeStr = now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
                label.title = 'Last auto-synced at ' + timeStr;
            }
        }).catch(() => {
            isAutoSyncing = false;
            if (spinner) spinner.classList.add('d-none');
        });
    }, 10000); // 10 seconds
}

function stopAutoSync() {
    if (autoSyncInterval) {
        clearInterval(autoSyncInterval);
        autoSyncInterval = null;
    }
}

function toggleAutoSync(enabled) {
    if (enabled) {
        startAutoSync();
        localStorage.setItem('ai_tools_auto_sync', '1');
    } else {
        stopAutoSync();
        localStorage.setItem('ai_tools_auto_sync', '0');
    }
}

document.addEventListener('DOMContentLoaded', function() {
    var saved = localStorage.getItem('ai_tools_auto_sync');
    var switchEl = document.getElementById('autoSyncSwitch');
    if (saved === '0') {
        if (switchEl) switchEl.checked = false;
    } else {
        if (switchEl) switchEl.checked = true;
        startAutoSync();
    }

    document.addEventListener('click', function(event) {
        var btn = event.target.closest('.btn-edit-product');
        if (!btn) return;
        openEdit(
            btn.dataset.id,
            btn.dataset.name,
            btn.dataset.description,
            btn.dataset.categoryId,
            parseFloat(btn.dataset.markupPct) || 0,
            parseFloat(btn.dataset.markupFixed) || 0,
            parseInt(btn.dataset.sortOrder) || 0
        );
    });

    var filterForm = document.querySelector('form input[name="search"]')?.closest('form');
    var results = document.getElementById('admin-ai-product-results');
    if (filterForm && results) {
        var searchInput = filterForm.querySelector('input[name="search"]');
        var statusSelect = filterForm.querySelector('select[name="status"]');
        var debounceTimer;
        var activeRequest;

        async function loadAdminProducts(url) {
            if (activeRequest) activeRequest.abort();
            activeRequest = new AbortController();
            results.setAttribute('aria-busy', 'true');
            results.style.opacity = '0.55';

            try {
                var response = await fetch(url, {
                    headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' },
                    signal: activeRequest.signal
                });
                if (!response.ok) throw new Error('Product search request failed');

                var html = await response.text();
                var parsed = new DOMParser().parseFromString(html, 'text/html');
                var updatedResults = parsed.getElementById('admin-ai-product-results');
                if (!updatedResults) throw new Error('Product results could not be loaded');

                results.innerHTML = updatedResults.innerHTML;
                var nextUrl = new URL(url, window.location.origin);
                window.history.replaceState({}, '', nextUrl.pathname + nextUrl.search);
            } catch (error) {
                if (error.name !== 'AbortError') console.error('Admin AI Tools search failed:', error);
            } finally {
                results.setAttribute('aria-busy', 'false');
                results.style.opacity = '';
            }
        }

        function buildAdminUrl() {
            var url = new URL(filterForm.action || window.location.href, window.location.origin);
            var data = new FormData(filterForm);
            url.search = '';
            for (var pair of data.entries()) {
                if (String(pair[1]).trim() !== '') url.searchParams.set(pair[0], pair[1]);
            }
            return url;
        }

        if (searchInput) {
            searchInput.addEventListener('input', function() {
                clearTimeout(debounceTimer);
                debounceTimer = setTimeout(function() { loadAdminProducts(buildAdminUrl()); }, 300);
            });
        }

        if (statusSelect) {
            statusSelect.addEventListener('change', function() {
                clearTimeout(debounceTimer);
                loadAdminProducts(buildAdminUrl());
            });
        }

        filterForm.addEventListener('submit', function(event) {
            event.preventDefault();
            clearTimeout(debounceTimer);
            loadAdminProducts(buildAdminUrl());
        });

        results.addEventListener('click', function(event) {
            var link = event.target.closest('.pagination a');
            if (!link) return;
            event.preventDefault();
            loadAdminProducts(link.href);
        });
    }
});
</script>
@endpush


