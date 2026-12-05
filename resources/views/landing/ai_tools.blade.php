@extends('layouts.marketing')

@section('title', 'AI Tools & Software Subscriptions | ' . $siteName)
@section('meta_description', 'Explore AI tools and software subscriptions on Linkocial. Compare available digital tools, check current prices and manage purchases from one account.')

@section('content')
<header class="py-5" style="padding-top: 150px !important; background: radial-gradient(circle at 50% 0%, rgba(99,102,241,.12), transparent 65%);">
    <div class="container text-center py-4">
        <span class="badge rounded-pill px-3 py-2 mb-3" style="background: rgba(99,102,241,.1); color: #4f46e5;">AI TOOLS MARKETPLACE</span>
        <h1 class="display-5 fw-bold mb-3">Explore AI Tools &amp; Software Subscriptions</h1>
        <p class="lead text-muted mx-auto mb-4" style="max-width: 780px;">Discover useful AI-powered tools and software in one marketplace. Browse the available catalogue, review product details and check current pricing before placing an order.</p>
        @auth
            <a href="{{ route('ai-tools.index') }}" class="btn btn-primary btn-lg rounded-pill px-5">Browse AI Tools <i class="fa-solid fa-arrow-right ms-2"></i></a>
        @else
            <a href="{{ route('register') }}" class="btn btn-primary btn-lg rounded-pill px-5">Create an Account <i class="fa-solid fa-arrow-right ms-2"></i></a>
        @endauth
    </div>
</header>
<section class="py-5">
    <div class="container">
        <div class="row g-4">
            <div class="col-md-4"><div class="h-100 p-4 rounded-4 border"><i class="fa-solid fa-magnifying-glass text-primary fs-2 mb-3"></i><h2 class="h5 fw-bold">Browse available tools</h2><p class="text-muted mb-0">Explore the current AI tools catalogue and review each product's description and availability.</p></div></div>
            <div class="col-md-4"><div class="h-100 p-4 rounded-4 border"><i class="fa-solid fa-tags text-primary fs-2 mb-3"></i><h2 class="h5 fw-bold">Check current pricing</h2><p class="text-muted mb-0">View the latest listed price and product details in the marketplace before deciding what to purchase.</p></div></div>
            <div class="col-md-4"><div class="h-100 p-4 rounded-4 border"><i class="fa-solid fa-receipt text-primary fs-2 mb-3"></i><h2 class="h5 fw-bold">Manage your orders</h2><p class="text-muted mb-0">Use your Linkocial account to access the AI tools marketplace and review your order history.</p></div></div>
        </div>
    </div>
</section>
<section class="py-5 bg-light">
    <div class="container text-center">
        <h2 class="h3 fw-bold mb-3">One account for your digital services</h2>
        <p class="text-muted mx-auto mb-4" style="max-width: 720px;">Linkocial also brings together social media promotion, virtual number services and a digital products marketplace.</p>
        <div class="d-flex flex-wrap justify-content-center gap-2">
            <a href="{{ route('services.vn-marketing') }}" class="btn btn-outline-primary rounded-pill">Virtual Numbers</a>
            <a href="{{ route('services.marketplace-marketing') }}" class="btn btn-outline-primary rounded-pill">Digital Products</a>
            <a href="{{ route('landing') }}#services" class="btn btn-outline-primary rounded-pill">Explore Linkocial</a>
        </div>
    </div>
</section>
@endsection
