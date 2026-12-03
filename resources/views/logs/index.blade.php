@extends('layouts.app')

@section('header_title', 'Logs & Accounts')

@push('styles')
<style>
    /* Mode Tabs: All Categories & All Products */
    .marketplace-nav-tabs-wrapper {
        display: flex;
        align-items: center;
        gap: 8px;
    }
    .marketplace-nav-tabs {
        display: inline-flex;
        background: var(--bg-surface, #ffffff);
        border: 1.5px solid var(--border-color, #e2e8f0);
        padding: 4px;
        box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
    }
    .marketplace-nav-tab-btn {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 8px 20px;
        font-size: 0.85rem;
        font-weight: 700;
        color: var(--text-muted, #64748b);
        border: none;
        background: transparent;
        transition: all 0.2s ease;
        cursor: pointer;
        text-decoration: none;
        white-space: nowrap;
    }
    .marketplace-nav-tab-btn:hover {
        color: var(--text-main, #0f172a);
    }
    .marketplace-nav-tab-btn.active {
        background: var(--primary-color, #6366f1) !important;
        color: #ffffff !important;
        box-shadow: 0 4px 12px rgba(99, 102, 241, 0.28);
    }
    .marketplace-nav-tab-btn .tab-badge-counter {
        font-size: 0.72rem;
        font-weight: 700;
        padding: 2px 7px;
        border-radius: 10px;
        background: rgba(0, 0, 0, 0.07);
        color: inherit;
    }
    .marketplace-nav-tab-btn.active .tab-badge-counter {
        background: rgba(255, 255, 255, 0.25);
        color: #ffffff;
    }

    /* Compact swipeable HOT PICKS carousel */
    .hot-picks-track {
        display: flex;
        flex-wrap: nowrap;
        overflow-x: auto;
        overflow-y: hidden;
        gap: 12px;
        padding: 2px 2px 12px;
        scroll-snap-type: x mandatory;
        scroll-padding-inline: 2px;
        -webkit-overflow-scrolling: touch;
        scrollbar-width: thin;
        scrollbar-color: var(--border-color, #cbd5e1) transparent;
    }
    .hot-picks-track > .col {
        flex: 0 0 86%;
        width: 86%;
        max-width: 86%;
        scroll-snap-align: start;
    }
    .hot-picks-track .log-card {
        height: 100%;
    }
    @media (min-width: 576px) {
        .hot-picks-track > .col {
            flex-basis: 46%;
            width: 46%;
            max-width: 46%;
        }
    }
    @media (min-width: 992px) {
        .hot-picks-track > .col {
            flex-basis: 32%;
            width: 32%;
            max-width: 32%;
        }
    }
    @media (max-width: 575.98px) {
        .hot-picks-section {
            margin-bottom: 1.5rem !important;
        }
        .hot-picks-section .hot-picks-heading {
            margin-bottom: 0.65rem !important;
        }
        .hot-picks-track {
            gap: 10px;
            padding-bottom: 8px;
        }
        .hot-picks-track .log-card {
            padding: 12px !important;
        }
    }
    .explore-products-banner {
        border: 1px solid var(--border-color, #e2e8f0);
        border-radius: 16px;
        background: var(--bg-surface, #ffffff);
    }
    [data-theme="dark"] .explore-products-banner {
        background: #1e293b;
        border-color: #334155;
    }

    /* Category Cards Grid */
    .category-card {
        background: var(--bg-surface, #ffffff);
        border: 1.5px solid var(--border-color, #e2e8f0);
        border-radius: 16px;
        padding: 16px;
        transition: transform 0.2s ease, box-shadow 0.2s ease, border-color 0.2s ease;
        box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
        cursor: pointer;
        position: relative;
        overflow: hidden;
    }
    .category-card:hover {
        transform: translateY(-3px);
        border-color: var(--primary-color, #6366f1);
        box-shadow: 0 8px 24px rgba(99, 102, 241, 0.12);
    }
    .category-card-name {
        color: var(--text-main, #0f172a) !important;
        font-size: 0.92rem;
        line-height: 1.35;
        word-break: break-word;
        transition: color 0.15s ease;
    }
    .category-card:hover .category-card-name {
        color: var(--primary-color, #6366f1) !important;
    }
    .category-card-count {
        color: var(--text-muted, #64748b) !important;
        font-size: 0.78rem;
        font-weight: 500;
    }

    @media (max-width: 576px) {
        .category-card {
            padding: 13px 11px;
            border-radius: 14px;
        }
        .category-card-name {
            font-size: 0.85rem;
        }
        .category-card-count {
            font-size: 0.74rem;
        }
        .marketplace-nav-tab-btn {
            padding: 6px 14px;
            font-size: 0.78rem;
        }
    }

    /* Horizontally Sliding Category Pills */
    .cat-tabs-container {
        display: flex;
        align-items: center;
        gap: 8px;
        overflow-x: auto;
        padding-bottom: 6px;
        scrollbar-width: none;
        -ms-overflow-style: none;
        -webkit-overflow-scrolling: touch;
        scroll-behavior: smooth;
    }
    .cat-tabs-container::-webkit-scrollbar {
        display: none;
    }
    .cat-tab-btn {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 7px 15px;
        border-radius: 20px;
        font-size: 0.8rem;
        font-weight: 600;
        text-decoration: none;
        color: var(--text-main, #1e293b);
        background: var(--bg-surface, #ffffff);
        border: 1.5px solid var(--border-color, #e2e8f0);
        transition: all 0.18s ease;
        white-space: nowrap;
        box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
        flex-shrink: 0;
        cursor: pointer;
    }
    .cat-tab-btn:hover {
        color: var(--primary-color, #6366f1);
        border-color: var(--primary-color, #6366f1);
        background: var(--bg-surface, #ffffff);
        transform: translateY(-1px);
    }
    .cat-tab-btn.active {
        color: #ffffff !important;
        background: var(--primary-color, #6366f1) !important;
        border-color: var(--primary-color, #6366f1) !important;
        box-shadow: 0 4px 12px rgba(99, 102, 241, 0.28);
    }
    .cat-tab-btn .badge-count {
        font-size: 0.7rem;
        padding: 2px 7px;
        border-radius: 10px;
        background: rgba(0, 0, 0, 0.07);
        color: inherit;
    }
    .cat-tab-btn.active .badge-count {
        background: rgba(255, 255, 255, 0.25);
        color: #ffffff;
    }

    .log-card {
        background: var(--bg-surface, #ffffff);
        border: 1px solid var(--border-color, #e2e8f0);
        border-radius: 16px;
        transition: transform 0.2s ease, box-shadow 0.2s ease, border-color 0.2s ease;
        box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
    }
    .log-card:hover {
        transform: translateY(-2px);
        box-shadow: 0 6px 20px rgba(0, 0, 0, 0.07);
        border-color: #cbd5e1;
    }
    .border-hot-pick {
        border-color: rgba(239, 68, 68, 0.35) !important;
        background: linear-gradient(180deg, rgba(254, 242, 242, 0.4) 0%, var(--bg-surface, #ffffff) 100%);
    }
    .border-hot-pick:hover {
        border-color: rgba(239, 68, 68, 0.6) !important;
        box-shadow: 0 6px 20px rgba(239, 68, 68, 0.12);
    }

    .log-title-link {
        color: var(--text-main, #0f172a) !important;
        transition: color 0.15s ease;
        white-space: normal !important;
        word-break: break-word;
        overflow-wrap: anywhere;
    }
    .log-title-link:hover {
        color: var(--primary-color, #6366f1) !important;
        text-decoration: underline !important;
    }

    .search-input-box {
        background: var(--bg-surface, #ffffff);
        border: 1.5px solid var(--border-color, #e2e8f0);
        border-radius: 12px;
        color: var(--text-main, #0f172a);
        font-size: 0.85rem;
        transition: all 0.2s ease;
    }
    .search-input-box:focus {
        background: var(--bg-surface, #ffffff);
        border-color: var(--primary-color, #6366f1);
        box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.15);
        color: var(--text-main, #0f172a);
    }
    .cat-select-dropdown {
        background-color: var(--bg-surface, #ffffff);
        color: var(--text-main, #0f172a);
        border: 1.5px solid var(--border-color, #e2e8f0);
        border-radius: 12px;
        font-size: 0.82rem;
        font-weight: 600;
        cursor: pointer;
    }
    .cat-select-dropdown:focus {
        border-color: var(--primary-color, #6366f1);
        box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.15);
        outline: none;
    }

    /* Asynchronous Loading States */
    .regular-catalogue-wrapper {
        min-height: 250px;
    }
    #marketplace-catalogue-container {
        transition: opacity 0.18s ease;
    }
    #marketplace-catalogue-container.is-loading {
        opacity: 0.45;
        pointer-events: none;
    }
    .catalogue-loading-indicator {
        position: absolute;
        top: 24px;
        left: 50%;
        transform: translateX(-50%);
        background: var(--bg-surface, #ffffff);
        border: 1px solid var(--border-color, #e2e8f0);
        padding: 6px 16px;
        border-radius: 20px;
        box-shadow: 0 4px 14px rgba(0, 0, 0, 0.08);
        z-index: 10;
        display: flex;
        align-items: center;
        color: var(--text-main, #0f172a);
    }

    /* Dark Mode Overrides */
    [data-theme="dark"] .marketplace-nav-tabs {
        background: #1e293b;
        border-color: #334155;
    }
    [data-theme="dark"] .marketplace-nav-tab-btn {
        color: #94a3b8;
    }
    [data-theme="dark"] .marketplace-nav-tab-btn:hover {
        color: #f8fafc;
    }
    [data-theme="dark"] .marketplace-nav-tab-btn .tab-badge-counter {
        background: rgba(255, 255, 255, 0.12);
        color: #e2e8f0;
    }
    [data-theme="dark"] .category-card {
        background: #1e293b;
        border-color: #334155;
    }
    [data-theme="dark"] .category-card:hover {
        border-color: rgba(99, 102, 241, 0.6);
        box-shadow: 0 8px 24px rgba(0, 0, 0, 0.35);
    }
    [data-theme="dark"] .category-card-name {
        color: #f8fafc !important;
    }
    [data-theme="dark"] .category-card-count {
        color: #94a3b8 !important;
    }
    [data-theme="dark"] .cat-tab-btn {
        background: rgba(255, 255, 255, 0.05);
        border-color: rgba(255, 255, 255, 0.1);
        color: #e2e8f0;
    }
    [data-theme="dark"] .cat-tab-btn:hover {
        background: rgba(255, 255, 255, 0.1);
        color: #ffffff;
    }
    [data-theme="dark"] .cat-tab-btn .badge-count {
        background: rgba(255, 255, 255, 0.12);
        color: #e2e8f0;
    }
    [data-theme="dark"] .log-card {
        background: #1e293b;
        border-color: #334155;
    }
    [data-theme="dark"] .log-card:hover {
        border-color: rgba(99, 102, 241, 0.5);
    }
    [data-theme="dark"] .border-hot-pick {
        background: linear-gradient(180deg, rgba(239, 68, 68, 0.08) 0%, #1e293b 100%);
        border-color: rgba(239, 68, 68, 0.4) !important;
    }
    [data-theme="dark"] .log-title-link {
        color: #f8fafc !important;
    }
    [data-theme="dark"] .log-title-link:hover {
        color: #818cf8 !important;
    }
    [data-theme="dark"] .search-input-box,
    [data-theme="dark"] .cat-select-dropdown {
        background: #1e293b;
        border-color: #334155;
        color: #f8fafc;
    }
    [data-theme="dark"] .catalogue-loading-indicator {
        background: #1e293b;
        border-color: #334155;
        color: #f8fafc;
    }
</style>
@endpush

@section('content')
<div class="container-fluid py-2">
    
    @include('partials.service_ticker', ['service' => 'logs'])

    @if(session('success'))
        <div class="alert alert-success border-0 py-2 px-3 rounded-3 mb-3 d-flex align-items-center gap-2" style="font-size: 0.85rem;">
            <i class="fa-solid fa-circle-check text-success"></i>
            <div>{{ session('success') }}</div>
        </div>
    @endif
    @if(session('error'))
        <div class="alert alert-danger border-0 py-2 px-3 rounded-3 mb-3 d-flex align-items-center gap-2" style="font-size: 0.85rem;">
            <i class="fa-solid fa-circle-exclamation text-danger"></i>
            <div>{{ session('error') }}</div>
        </div>
    @endif

    <!-- 1. Marketplace Heading, Introduction and Purchases Shortcut -->
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center mb-3 gap-2">
        <div>
            <h4 class="fw-bold mb-1 d-flex align-items-center gap-2" style="color: var(--text-main, #0f172a);">
                <span>Logs & Accounts Marketplace</span>
            </h4>
            <p class="text-muted small mb-0">Browse verified accounts, aged profiles, and developer tools with instant automated delivery.</p>
        </div>
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <a href="{{ route('logs.history') }}" class="btn btn-outline-primary py-2 px-3 d-inline-flex align-items-center gap-2 fw-semibold rounded-3 shadow-sm text-nowrap" style="font-size: 0.82rem;" title="View all your purchased accounts">
                <i class="fa-solid fa-clock-rotate-left"></i>
                <span>My Purchases</span>
            </a>
        </div>
    </div>

    <!-- 1b. Mode Navigation Tabs: All Categories & All Products -->
    <div class="marketplace-nav-tabs-wrapper mb-3">
        <div class="marketplace-nav-tabs rounded-pill" role="tablist" aria-label="Marketplace Views">
            <button type="button" 
                    role="tab"
                    aria-selected="{{ $activeTab === 'categories' ? 'true' : 'false' }}"
                    aria-controls="all-categories-view"
                    tabindex="{{ $activeTab === 'categories' ? '0' : '-1' }}"
                    class="marketplace-nav-tab-btn rounded-pill {{ $activeTab === 'categories' ? 'active' : '' }}" 
                    id="tab-btn-categories" 
                    data-mode="categories"
                    title="View all marketplace categories in grid layout">
                <i class="fa-solid fa-shapes"></i>
                <span>All Categories</span>
                <span class="tab-badge-counter ms-1">{{ $categories->count() }}</span>
            </button>
            <button type="button" 
                    role="tab"
                    aria-selected="{{ $activeTab === 'products' ? 'true' : 'false' }}"
                    aria-controls="all-products-view"
                    tabindex="{{ $activeTab === 'products' ? '0' : '-1' }}"
                    class="marketplace-nav-tab-btn rounded-pill {{ $activeTab === 'products' ? 'active' : '' }}" 
                    id="tab-btn-products" 
                    data-mode="products"
                    title="Browse all available marketplace products">
                <i class="fa-solid fa-boxes-stacked"></i>
                <span>All Products</span>
                <span class="tab-badge-counter ms-1">{{ $totalActiveCount }}</span>
            </button>
        </div>
    </div>

    <!-- Search Input & Quick Select Dropdown -->
    <div class="row mb-4 g-2 align-items-center">
        <!-- Search Input -->
        <div class="{{ $activeTab === 'categories' ? 'col-12' : 'col-12 col-md-7 col-lg-8' }}" id="search-input-col">
            <form id="marketplace-search-form" action="{{ route('logs.index') }}" method="GET">
                <input type="hidden" name="tab" id="search-hidden-tab" value="{{ $activeTab }}">
                <input type="hidden" name="category" id="search-hidden-category" value="{{ $selectedCategory ? $selectedCategory->id : '' }}">
                <div class="position-relative">
                    <i class="fa-solid fa-magnifying-glass position-absolute text-muted" style="top: 50%; left: 14px; transform: translateY(-50%); font-size: 0.85rem;"></i>
                    <input type="text" 
                           name="search" 
                           id="marketplace-search-input" 
                           class="form-control search-input-box ps-5 py-2.5" 
                           placeholder="{{ $activeTab === 'categories' ? 'Search categories by name...' : 'Search accounts by name, platform, country...' }}" 
                           value="{{ request('search') }}"
                           autocomplete="off">
                    <button type="button" 
                            id="marketplace-clear-search-btn" 
                            class="position-absolute text-muted border-0 bg-transparent p-0 {{ request('search') ? '' : 'd-none' }}" 
                            style="top: 50%; right: 14px; transform: translateY(-50%); font-size: 0.85rem;" 
                            title="Clear search">
                        <i class="fa-solid fa-xmark"></i>
                    </button>
                </div>
            </form>
        </div>

        <!-- Quick Category Select (Dropdown for quick jumping in All Products) -->
        <div class="col-12 col-md-5 col-lg-4 {{ $activeTab === 'categories' ? 'd-none' : '' }}" id="category-dropdown-col">
            <select id="marketplace-category-select" class="form-select cat-select-dropdown w-100 py-2.5">
                <option value="{{ route('logs.index', array_merge(request()->except('category', 'category_id', 'page'), ['tab' => 'products'])) }}" data-category-id="" {{ !$selectedCategory ? 'selected' : '' }}>
                    All Categories ({{ $totalActiveCount }})
                </option>
                @foreach($categories as $category)
                    @php
                        $isSelected = ($selectedCategory && $selectedCategory->id == $category->id);
                        $count = $category->active_products_count;
                    @endphp
                    <option value="{{ route('logs.index', array_merge(request()->except('category', 'category_id', 'page'), ['category' => $category->id, 'tab' => 'products'])) }}" data-category-id="{{ $category->id }}" {{ $isSelected ? 'selected' : '' }}>
                        {{ $category->name }} ({{ $count }})
                    </option>
                @endforeach
            </select>
        </div>
    </div>

    <!-- VIEW A: ALL CATEGORIES VIEW (2-column on mobile, responsive on tablet/desktop) -->
    <section id="all-categories-view" role="tabpanel" aria-labelledby="tab-btn-categories" class="{{ $activeTab === 'categories' ? '' : 'd-none' }} mb-5">
        <div class="d-flex align-items-center justify-content-between mb-3">
            <h6 class="fw-bold text-uppercase text-muted small mb-0" style="letter-spacing: 0.5px;">
                <i class="fa-solid fa-shapes text-primary me-1"></i> Available Categories
            </h6>
            <span id="categories-matching-label" class="text-muted small">
                Showing all {{ $categories->count() }} categories
            </span>
        </div>

        <!-- Categories Responsive Grid (2 columns on mobile) -->
        <div class="row row-cols-2 row-cols-sm-3 row-cols-md-4 row-cols-lg-6 g-2 g-md-3" id="categories-grid-container">
            @forelse($categories as $cat)
                @include('logs.partials.category_card', ['category' => $cat])
            @empty
                <div class="col-12">
                    <div class="text-center py-5 rounded-4" style="background: var(--bg-surface, #ffffff); border: 1.5px dashed var(--border-color, #e2e8f0);">
                        <i class="fa-solid fa-layer-group fa-2x text-muted opacity-50 mb-2"></i>
                        <h6 class="fw-semibold mb-1" style="font-size: 0.9rem; color: var(--text-main, #0f172a);">No categories found</h6>
                        <p class="text-muted small mb-0">No marketplace categories are currently active.</p>
                    </div>
                </div>
            @endforelse

            <!-- Empty State for Live Category Search Filter -->
            <div id="categories-empty-search" class="col-12 d-none">
                <div class="text-center py-5 rounded-4" style="background: var(--bg-surface, #ffffff); border: 1.5px dashed var(--border-color, #e2e8f0);">
                    <i class="fa-solid fa-folder-open fa-2x text-muted opacity-50 mb-2"></i>
                    <h6 class="fw-semibold mb-1" style="color: var(--text-main, #0f172a);">No matching categories</h6>
                    <p class="text-muted small mb-3">We couldn't find any category matching "<span id="empty-search-term" class="fw-bold text-primary"></span>".</p>
                    <button type="button" class="btn btn-sm btn-primary-custom rounded-pill px-3 py-1.5 fw-semibold" id="btn-clear-category-search">
                        <i class="fa-solid fa-xmark me-1"></i> Clear Search
                    </button>
                </div>
            </div>
        </div>
    </section>

    <!-- VIEW B: ALL PRODUCTS VIEW (Existing Catalogue, Category Bar, HOT PICKS & Pagination) -->
    <div id="all-products-view" role="tabpanel" aria-labelledby="tab-btn-products" class="{{ $activeTab === 'products' ? '' : 'd-none' }}">
        <!-- 2. Horizontally Sliding Category Bar (Placed ABOVE HOT PICKS 🔥) -->
        <section class="category-navigation-section mb-4">
            <div class="d-flex align-items-center justify-content-between mb-2">
                <h6 class="fw-bold text-uppercase text-muted small mb-0" style="letter-spacing: 0.5px;">
                    Categories
                </h6>
                <span id="active-category-label" class="text-muted small">
                    @if($selectedCategory)
                        Filtered: <strong class="text-primary">{{ $selectedCategory->name }}</strong>
                    @else
                        Showing all categories
                    @endif
                </span>
            </div>

            <!-- Horizontal scrollable category bar -->
            <div id="marketplace-category-tabs" class="cat-tabs-container">
                <!-- All Pill -->
                <a href="{{ route('logs.index', array_merge(request()->except('category', 'category_id', 'page'), ['tab' => 'products'])) }}" 
                   class="cat-tab-btn {{ !$selectedCategory ? 'active' : '' }}" 
                   data-category-id="" 
                   data-category-name="All">
                    <i class="fa-solid fa-border-all"></i>
                    <span>All</span>
                    <span class="badge-count">{{ $totalActiveCount }}</span>
                </a>

                <!-- Individual Category Tabs -->
                @foreach($categories as $cat)
                    @php
                        $isTabActive = ($selectedCategory && $selectedCategory->id == $cat->id);
                        $catCount = $cat->active_products_count ?? $cat->products_count ?? $cat->products()->where('is_active', true)->count();
                    @endphp
                    <a href="{{ route('logs.index', array_merge(request()->except('category', 'category_id', 'page'), ['category' => $cat->id, 'tab' => 'products'])) }}" 
                       class="cat-tab-btn {{ $isTabActive ? 'active' : '' }}" 
                       data-category-id="{{ $cat->id }}" 
                       data-category-name="{{ $cat->name }}">
                        <span>{{ $cat->name }}</span>
                        <span class="badge-count">{{ $catCount }}</span>
                    </a>
                @endforeach
            </div>
        </section>

        <!-- 3. HOT PICKS 🔥 Section (Only Admin-Selected Products, Below Category Bar) -->
        <section class="hot-picks-section mb-4">
            <div class="d-flex align-items-center justify-content-between hot-picks-heading mb-2">
                <div class="d-flex align-items-center gap-2">
                    <span class="badge bg-danger rounded-pill px-2.5 py-1 text-white fw-bold shadow-xs">
                        <i class="fa-solid fa-fire-flame-curved"></i> FEATURED
                    </span>
                    <h5 class="fw-bold mb-0 text-uppercase tracking-wide" style="font-size: 1.05rem; letter-spacing: 0.5px;">
                        HOT PICKS 🔥
                    </h5>
                </div>
                @if($hotProducts->isNotEmpty())
                    <span class="text-muted small d-none d-sm-inline">
                        Swipe to explore · {{ $hotProducts->count() }} {{ \Illuminate\Support\Str::plural('item', $hotProducts->count()) }}
                    </span>
                @endif
            </div>

            @if($hotProducts->isNotEmpty())
                <div class="hot-picks-track" aria-label="Featured products. Swipe horizontally to explore">
                    @foreach($hotProducts as $hotProd)
                        @include('logs.partials.product_card', ['product' => $hotProd, 'isHotCard' => true])
                    @endforeach
                </div>
            @else
                <div class="p-3 text-center rounded-4 border border-dashed text-muted bg-light-subtle">
                    <i class="fa-solid fa-fire text-secondary opacity-40 fa-lg me-1"></i>
                    <span class="small fw-semibold">No products currently featured in HOT PICKS.</span>
                </div>
            @endif
        </section>

        <!-- Explore more products -->
        <section class="explore-products-banner p-3 p-md-4 mb-4 d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-3">
            <div>
                <h6 class="fw-bold mb-1">Explore Our Other Products</h6>
                <p class="text-muted small mb-0">Discover more products and services in our marketplace.</p>
            </div>
            <a href="#regular-catalogue" class="btn btn-primary-custom rounded-pill px-4 py-2 fw-semibold text-nowrap">
                <i class="fa-solid fa-compass me-1"></i> Explore Products
            </a>
        </section>

        <!-- 4. Regular Product Catalogue and 5. Pagination Controls -->
        <section id="regular-catalogue" class="regular-catalogue-wrapper position-relative mb-4">
            <div id="marketplace-catalogue-container">
                @include('logs.partials.catalogue_section', [
                    'products' => $products,
                    'selectedCategory' => $selectedCategory,
                    'totalActiveCount' => $totalActiveCount,
                    'hotPickIds' => $hotPickIds
                ])
            </div>

            <!-- Subtle Non-blocking Loading Indicator -->
            <div id="catalogue-loading-indicator" class="catalogue-loading-indicator d-none">
                <div class="spinner-border spinner-border-sm text-primary me-2" role="status"></div>
                <span class="small fw-semibold">Loading accounts...</span>
            </div>
        </section>
    </div>

</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const tabBtnCategories = document.getElementById('tab-btn-categories');
    const tabBtnProducts = document.getElementById('tab-btn-products');
    const allCategoriesView = document.getElementById('all-categories-view');
    const allProductsView = document.getElementById('all-products-view');
    const searchHiddenTab = document.getElementById('search-hidden-tab');
    const searchInput = document.getElementById('marketplace-search-input');
    const searchInputCol = document.getElementById('search-input-col');
    const categoryDropdownCol = document.getElementById('category-dropdown-col');
    const searchForm = document.getElementById('marketplace-search-form');
    const clearSearchBtn = document.getElementById('marketplace-clear-search-btn');

    const categoriesGrid = document.getElementById('categories-grid-container');
    const categoriesEmptySearch = document.getElementById('categories-empty-search');
    const emptySearchTerm = document.getElementById('empty-search-term');
    const btnClearCategorySearch = document.getElementById('btn-clear-category-search');
    const categoriesMatchingLabel = document.getElementById('categories-matching-label');

    const tabsContainer = document.getElementById('marketplace-category-tabs');
    const categorySelect = document.getElementById('marketplace-category-select');
    const catalogueContainer = document.getElementById('marketplace-catalogue-container');
    const loadingIndicator = document.getElementById('catalogue-loading-indicator');
    const searchHiddenCategory = document.getElementById('search-hidden-category');
    const activeCategoryLabel = document.getElementById('active-category-label');

    let currentMode = '{{ $activeTab }}';
    let currentAbortController = null;
    let requestSeq = 0;

    // Independent search state separation: avoids category & product searches mixing
    let categorySearchTerm = (currentMode === 'categories') ? {!! json_encode((string) request('search', '')) !!} : '';
    let productSearchTerm = (currentMode === 'products') ? {!! json_encode((string) request('search', '')) !!} : '';

    /**
     * Switch Mode Tab (All Categories vs All Products)
     */
    function switchMode(newMode, pushHistory = true) {
        if (currentMode === newMode) return;

        // 1. Preserve search term of the mode we are leaving
        if (currentMode === 'categories') {
            if (searchInput) {
                categorySearchTerm = searchInput.value.trim();
            }
        } else {
            if (searchInput) {
                productSearchTerm = searchInput.value.trim();
            }
        }

        currentMode = newMode;
        if (searchHiddenTab) {
            searchHiddenTab.value = newMode;
        }

        if (newMode === 'categories') {
            // Abort any in-flight product loading requests immediately
            if (currentAbortController) {
                currentAbortController.abort();
            }
            if (catalogueContainer) {
                catalogueContainer.classList.remove('is-loading');
            }
            if (loadingIndicator) {
                loadingIndicator.classList.add('d-none');
            }

            // Update tab styles and ARIA states
            tabBtnCategories?.classList.add('active');
            tabBtnCategories?.setAttribute('aria-selected', 'true');
            tabBtnCategories?.setAttribute('tabindex', '0');
            tabBtnProducts?.classList.remove('active');
            tabBtnProducts?.setAttribute('aria-selected', 'false');
            tabBtnProducts?.setAttribute('tabindex', '-1');

            allCategoriesView?.classList.remove('d-none');
            allProductsView?.classList.add('d-none');

            // Responsive layout: search input expands on categories view
            if (searchInputCol) {
                searchInputCol.className = 'col-12';
            }
            if (categoryDropdownCol) {
                categoryDropdownCol.classList.add('d-none');
            }

            // Restore category search state
            if (searchInput) {
                searchInput.setAttribute('placeholder', 'Search categories by name...');
                searchInput.value = categorySearchTerm;
                if (clearSearchBtn) {
                    if (categorySearchTerm) {
                        clearSearchBtn.classList.remove('d-none');
                    } else {
                        clearSearchBtn.classList.add('d-none');
                    }
                }
                filterCategories(categorySearchTerm);
            }
        } else {
            // Update tab styles and ARIA states
            tabBtnProducts?.classList.add('active');
            tabBtnProducts?.setAttribute('aria-selected', 'true');
            tabBtnProducts?.setAttribute('tabindex', '0');
            tabBtnCategories?.classList.remove('active');
            tabBtnCategories?.setAttribute('aria-selected', 'false');
            tabBtnCategories?.setAttribute('tabindex', '-1');

            allProductsView?.classList.remove('d-none');
            allCategoriesView?.classList.add('d-none');

            if (searchInputCol) {
                searchInputCol.className = 'col-12 col-md-7 col-lg-8';
            }
            if (categoryDropdownCol) {
                categoryDropdownCol.classList.remove('d-none');
            }

            // Restore product search state
            if (searchInput) {
                searchInput.setAttribute('placeholder', 'Search accounts by name, platform, country...');
                searchInput.value = productSearchTerm;
                if (clearSearchBtn) {
                    if (productSearchTerm) {
                        clearSearchBtn.classList.remove('d-none');
                    } else {
                        clearSearchBtn.classList.add('d-none');
                    }
                }
            }
        }

        if (pushHistory) {
            const currentUrl = new URL(window.location.href);
            currentUrl.searchParams.set('tab', newMode);
            if (newMode === 'categories') {
                if (categorySearchTerm) {
                    currentUrl.searchParams.set('search', categorySearchTerm);
                } else {
                    currentUrl.searchParams.delete('search');
                }
                currentUrl.searchParams.delete('category');
                currentUrl.searchParams.delete('category_id');
                currentUrl.searchParams.delete('page');
            } else {
                if (productSearchTerm) {
                    currentUrl.searchParams.set('search', productSearchTerm);
                } else {
                    currentUrl.searchParams.delete('search');
                }
            }
            window.history.pushState({ mode: newMode, url: currentUrl.toString() }, '', currentUrl.toString());
        }
    }

    // Keyboard Arrow navigation between tabs (WAI-ARIA Tablist Pattern)
    tabBtnCategories?.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowRight' || e.key === 'ArrowDown') {
            e.preventDefault();
            tabBtnProducts?.focus();
            switchMode('products', true);
        }
    });

    tabBtnProducts?.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') {
            e.preventDefault();
            tabBtnCategories?.focus();
            switchMode('categories', true);
        }
    });

    if (tabBtnCategories) {
        tabBtnCategories.addEventListener('click', function () {
            switchMode('categories', true);
        });
    }

    if (tabBtnProducts) {
        tabBtnProducts.addEventListener('click', function () {
            switchMode('products', true);
        });
    }

    /**
     * Real-time filtering for categories grid
     */
    function filterCategories(query) {
        if (!categoriesGrid) return;

        const cards = categoriesGrid.querySelectorAll('.category-grid-col');
        const totalCards = cards.length;
        const normalizedQuery = (query || '').toLowerCase().trim();
        let visibleCount = 0;

        cards.forEach(function (card) {
            const catName = card.getAttribute('data-category-name') || '';
            if (!normalizedQuery || catName.includes(normalizedQuery)) {
                card.classList.remove('d-none');
                visibleCount++;
            } else {
                card.classList.add('d-none');
            }
        });

        // Toggle clear search button
        if (clearSearchBtn) {
            if (normalizedQuery) {
                clearSearchBtn.classList.remove('d-none');
            } else {
                clearSearchBtn.classList.add('d-none');
            }
        }

        // Handle empty state
        if (categoriesEmptySearch) {
            if (visibleCount === 0 && totalCards > 0) {
                categoriesEmptySearch.classList.remove('d-none');
                if (emptySearchTerm) {
                    emptySearchTerm.textContent = query;
                }
            } else {
                categoriesEmptySearch.classList.add('d-none');
            }
        }

        // Update count label
        if (categoriesMatchingLabel) {
            if (normalizedQuery) {
                categoriesMatchingLabel.innerHTML = 'Showing <strong>' + visibleCount + '</strong> of ' + totalCards + ' categories';
            } else {
                categoriesMatchingLabel.textContent = 'Showing all ' + totalCards + ' categories';
            }
        }
    }

    // Live search input handling
    if (searchInput) {
        searchInput.addEventListener('input', function () {
            const val = this.value.trim();
            if (clearSearchBtn) {
                if (val) {
                    clearSearchBtn.classList.remove('d-none');
                } else {
                    clearSearchBtn.classList.add('d-none');
                }
            }

            if (currentMode === 'categories') {
                categorySearchTerm = val;
                filterCategories(val);
            } else {
                productSearchTerm = val;
            }
        });

        // Prevent full form submit reload on Enter when in categories view
        if (searchForm) {
            searchForm.addEventListener('submit', function (e) {
                if (currentMode === 'categories') {
                    e.preventDefault();
                    filterCategories(searchInput.value.trim());
                }
            });
        }
    }

    function resetCategorySearch() {
        categorySearchTerm = '';
        if (searchInput) {
            searchInput.value = '';
            searchInput.focus();
        }
        if (clearSearchBtn) {
            clearSearchBtn.classList.add('d-none');
        }
        filterCategories('');
    }

    if (clearSearchBtn) {
        clearSearchBtn.addEventListener('click', function () {
            if (currentMode === 'categories') {
                resetCategorySearch();
            } else {
                productSearchTerm = '';
                if (searchInput) {
                    searchInput.value = '';
                }
                if (clearSearchBtn) {
                    clearSearchBtn.classList.add('d-none');
                }
                // In products mode, reset to base URL without search
                const url = new URL(window.location.href);
                url.searchParams.delete('search');
                url.searchParams.delete('page');
                window.location.href = url.toString();
            }
        });
    }

    if (btnClearCategorySearch) {
        btnClearCategorySearch.addEventListener('click', resetCategorySearch);
    }

    /**
     * Intercept Category Card Clicks in All Categories view:
     * Seamlessly opens the selected category under All Products tab!
     */
    if (categoriesGrid) {
        categoriesGrid.addEventListener('click', function (e) {
            const card = e.target.closest('.category-card');
            if (!card) return;

            e.preventDefault();
            const targetUrl = card.getAttribute('href');
            const categoryId = card.getAttribute('data-category-id') || '';
            const categoryName = card.getAttribute('data-category-name') || '';

            // Synchronize product search state with target URL search query (empty for card navigation)
            const urlObj = new URL(targetUrl, window.location.origin);
            const searchVal = urlObj.searchParams.get('search') || '';
            productSearchTerm = searchVal;

            // Switch view to products mode
            switchMode('products', false);

            // Execute asynchronous category switch
            switchCategory(targetUrl, categoryId, categoryName, true);
        });
    }

    /**
     * Scroll target category button into center of the horizontal scroll container.
     */
    function scrollCategoryIntoCenter(buttonEl, smooth = true) {
        if (!tabsContainer || !buttonEl) return;

        const buttonCenter = buttonEl.offsetLeft + (buttonEl.offsetWidth / 2);
        const targetScrollLeft = buttonCenter - (tabsContainer.clientWidth / 2);
        const maxScrollLeft = tabsContainer.scrollWidth - tabsContainer.clientWidth;
        const clampedScrollLeft = Math.max(0, Math.min(targetScrollLeft, maxScrollLeft));

        tabsContainer.scrollTo({
            left: clampedScrollLeft,
            behavior: smooth ? 'smooth' : 'auto'
        });
    }

    // Scroll active category into view on initial page load if one is selected
    const initialActiveTab = tabsContainer ? tabsContainer.querySelector('.cat-tab-btn.active') : null;
    if (initialActiveTab) {
        setTimeout(function () {
            scrollCategoryIntoCenter(initialActiveTab, false);
        }, 50);
    }

    /**
     * Switch category asynchronously without full-page browser reload
     */
    async function switchCategory(targetUrl, categoryId, categoryName, pushToHistory = true) {
        const thisSeq = ++requestSeq;

        // Synchronize product search state with target URL search query
        const urlObj = new URL(targetUrl, window.location.origin);
        const searchInUrl = urlObj.searchParams.get('search') || '';
        productSearchTerm = searchInUrl;
        if (currentMode === 'products' && searchInput) {
            searchInput.value = searchInUrl;
            if (clearSearchBtn) {
                if (searchInUrl) {
                    clearSearchBtn.classList.remove('d-none');
                } else {
                    clearSearchBtn.classList.add('d-none');
                }
            }
        }

        // 1. Immediate visual highlighting (optimistic update)
        if (tabsContainer) {
            const allTabs = tabsContainer.querySelectorAll('.cat-tab-btn');
            allTabs.forEach(function (tab) {
                if (tab.getAttribute('data-category-id') === String(categoryId)) {
                    tab.classList.add('active');
                    scrollCategoryIntoCenter(tab, true);
                } else {
                    tab.classList.remove('active');
                }
            });
        }

        // 2. Synchronize quick category dropdown
        if (categorySelect) {
            Array.from(categorySelect.options).forEach(function (opt) {
                if (opt.getAttribute('data-category-id') === String(categoryId)) {
                    opt.selected = true;
                }
            });
        }

        // 3. Update search hidden input & label
        if (searchHiddenCategory) {
            searchHiddenCategory.value = categoryId || '';
        }
        if (activeCategoryLabel) {
            if (categoryId) {
                activeCategoryLabel.innerHTML = 'Filtered: <strong class="text-primary">' + escapeHtml(categoryName) + '</strong>';
            } else {
                activeCategoryLabel.textContent = 'Showing all categories';
            }
        }

        // 4. Update browser URL & history without full page reload
        if (pushToHistory) {
            window.history.pushState({ mode: 'products', categoryId: categoryId, categoryName: categoryName, url: targetUrl }, '', targetUrl);
        }

        // 5. Abort in-flight request if user rapidly clicked categories
        if (currentAbortController) {
            currentAbortController.abort();
        }
        currentAbortController = new AbortController();

        // 6. Subtle loading state
        if (catalogueContainer) {
            catalogueContainer.classList.add('is-loading');
        }
        if (loadingIndicator) {
            loadingIndicator.classList.remove('d-none');
        }

        try {
            const response = await fetch(targetUrl, {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                },
                signal: currentAbortController.signal
            });

            if (!response.ok) {
                throw new Error('Network response error (status ' + response.status + ')');
            }

            const data = await response.json();

            // Prevent stale race conditions
            if (thisSeq !== requestSeq) {
                return;
            }

            // Update catalogue HTML
            if (catalogueContainer && data.html) {
                catalogueContainer.innerHTML = data.html;
            }
        } catch (err) {
            if (err.name === 'AbortError') {
                return;
            }
            console.error('Category async load failed, falling back to page navigation:', err);
            // Hide loading indicators before navigating away
            if (catalogueContainer) {
                catalogueContainer.classList.remove('is-loading');
            }
            if (loadingIndicator) {
                loadingIndicator.classList.add('d-none');
            }
            window.location.href = targetUrl;
        } finally {
            if (thisSeq === requestSeq) {
                if (catalogueContainer) {
                    catalogueContainer.classList.remove('is-loading');
                }
                if (loadingIndicator) {
                    loadingIndicator.classList.add('d-none');
                }
            }
        }
    }

    function escapeHtml(text) {
        if (!text) return '';
        const div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    // Intercept category tab clicks in horizontal scroll bar
    if (tabsContainer) {
        tabsContainer.addEventListener('click', function (e) {
            const btn = e.target.closest('.cat-tab-btn');
            if (!btn) return;

            e.preventDefault();
            const targetUrl = btn.getAttribute('href');
            const categoryId = btn.getAttribute('data-category-id') || '';
            const categoryName = btn.getAttribute('data-category-name') || btn.querySelector('span')?.textContent?.trim() || '';

            switchCategory(targetUrl, categoryId, categoryName, true);
        });
    }

    // Intercept quick select dropdown change
    if (categorySelect) {
        categorySelect.addEventListener('change', function () {
            const selectedOption = categorySelect.options[categorySelect.selectedIndex];
            const targetUrl = categorySelect.value;
            const categoryId = selectedOption ? (selectedOption.getAttribute('data-category-id') || '') : '';
            const categoryName = selectedOption ? selectedOption.textContent.replace(/\s*\(\d+\)$/, '').trim() : '';

            switchCategory(targetUrl, categoryId, categoryName, true);
        });
    }

    // Intercept pagination clicks and filter resets inside catalogue container
    if (catalogueContainer) {
        catalogueContainer.addEventListener('click', function (e) {
            const link = e.target.closest('.pagination-link, .reset-filter-btn');
            if (!link) return;

            const targetUrl = link.getAttribute('href');
            if (!targetUrl || targetUrl === '#') return;

            e.preventDefault();

            // If clear all was clicked in banner, reset search input as well
            if (link.classList.contains('reset-filter-btn')) {
                productSearchTerm = '';
                if (searchInput) {
                    searchInput.value = '';
                }
                if (clearSearchBtn) {
                    clearSearchBtn.classList.add('d-none');
                }
            }

            const urlObj = new URL(targetUrl, window.location.origin);
            const catId = urlObj.searchParams.get('category') || urlObj.searchParams.get('category_id') || '';
            const activeTab = tabsContainer ? tabsContainer.querySelector(`.cat-tab-btn[data-category-id="${catId}"]`) : null;
            const catName = activeTab ? activeTab.getAttribute('data-category-name') : 'All';

            switchCategory(targetUrl, catId, catName, true);
        });
    }

    // Handle browser Back & Forward buttons (Full state and catalogue restoration)
    window.addEventListener('popstate', function (e) {
        const url = window.location.href;
        const urlObj = new URL(url);
        const modeParam = urlObj.searchParams.get('tab');
        const hasCategory = urlObj.searchParams.has('category') || urlObj.searchParams.has('category_id');
        const hasSearch = urlObj.searchParams.has('search');
        const hasPage = urlObj.searchParams.has('page');

        const shouldBeProducts = (modeParam === 'products') || (!modeParam && (hasCategory || hasSearch || hasPage));

        if (shouldBeProducts) {
            const searchVal = urlObj.searchParams.get('search') || '';
            productSearchTerm = searchVal;
            switchMode('products', false);
            const catId = urlObj.searchParams.get('category') || urlObj.searchParams.get('category_id') || '';
            const matchingTab = tabsContainer ? tabsContainer.querySelector(`.cat-tab-btn[data-category-id="${catId}"]`) : null;
            const catName = matchingTab ? (matchingTab.getAttribute('data-category-name') || 'All') : 'All';
            if (searchInput) {
                searchInput.value = searchVal;
                if (clearSearchBtn) {
                    if (searchVal) clearSearchBtn.classList.remove('d-none');
                    else clearSearchBtn.classList.add('d-none');
                }
            }
            switchCategory(url, catId, catName, false);
        } else {
            const searchVal = urlObj.searchParams.get('search') || '';
            categorySearchTerm = searchVal;
            switchMode('categories', false);
            if (searchInput) {
                searchInput.value = searchVal;
                if (clearSearchBtn) {
                    if (searchVal) clearSearchBtn.classList.remove('d-none');
                    else clearSearchBtn.classList.add('d-none');
                }
            }
            filterCategories(searchVal);
        }
    });

    // Run initial search filter if on categories view with search value
    if (currentMode === 'categories' && searchInput && searchInput.value.trim()) {
        filterCategories(searchInput.value.trim());
    }
});
</script>
@endpush
