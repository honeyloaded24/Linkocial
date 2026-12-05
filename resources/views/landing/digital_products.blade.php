@extends('layouts.marketing')

@section('title', 'Digital Products Marketplace | ' . $siteName)
@section('meta_description', 'Explore digital products, software tools, VPN and streaming-related offers on Linkocial. Review available listings and current details in one marketplace.')

@section('content')
<header class="py-5" style="padding-top: 150px !important; background: radial-gradient(circle at 50% 0%, rgba(245,158,11,.13), transparent 65%);">
    <div class="container text-center py-4">
        <span class="badge rounded-pill px-3 py-2 mb-3" style="background: rgba(245,158,11,.14); color: #92400e;">DIGITAL PRODUCTS</span>
        <h1 class="display-5 fw-bold mb-3">Explore the Linkocial Digital Products Marketplace</h1>
        <p class="lead text-muted mx-auto mb-4" style="max-width: 780px;">Browse a changing selection of digital products, software tools, VPN and streaming-related offers. Review each listing's description, availability and current price before ordering.</p>
        @auth
            <a href="{{ route('logs.index') }}" class="btn btn-warning btn-lg rounded-pill px-5 fw-bold">Browse Marketplace <i class="fa-solid fa-arrow-right ms-2"></i></a>
        @else
            <a href="{{ route('register') }}" class="btn btn-warning btn-lg rounded-pill px-5 fw-bold">Create an Account <i class="fa-solid fa-arrow-right ms-2"></i></a>
        @endauth
    </div>
</header>
<section class="py-5">
    <div class="container">
        <div class="row g-4">
            <div class="col-md-4"><div class="h-100 p-4 rounded-4 border"><i class="fa-solid fa-box-open text-warning fs-2 mb-3"></i><h2 class="h5 fw-bold">Digital products</h2><p class="text-muted mb-0">Explore digital listings and product categories currently available in the Linkocial marketplace.</p></div></div>
            <div class="col-md-4"><div class="h-100 p-4 rounded-4 border"><i class="fa-solid fa-shield-halved text-warning fs-2 mb-3"></i><h2 class="h5 fw-bold">VPN-related offers</h2><p class="text-muted mb-0">Find VPN-related products when available and review the listing details before purchase.</p></div></div>
            <div class="col-md-4"><div class="h-100 p-4 rounded-4 border"><i class="fa-solid fa-play-circle text-warning fs-2 mb-3"></i><h2 class="h5 fw-bold">Streaming and tools</h2><p class="text-muted mb-0">Check current streaming-related offers and digital tools in the marketplace catalogue.</p></div></div>
        </div>
    </div>
</section>
<section class="py-5 bg-light">
    <div class="container text-center">
        <h2 class="h3 fw-bold mb-3">More services from Linkocial</h2>
        <p class="text-muted mx-auto mb-4" style="max-width: 720px;">Use one Linkocial account to explore digital products, AI tools, virtual numbers and social media promotion services.</p>
        <div class="d-flex flex-wrap justify-content-center gap-2">
            <a href="{{ route('services.ai-tools-marketing') }}" class="btn btn-outline-primary rounded-pill">AI Tools</a>
            <a href="{{ route('services.vn-marketing') }}" class="btn btn-outline-primary rounded-pill">Virtual Numbers</a>
            <a href="{{ route('landing') }}#services" class="btn btn-outline-primary rounded-pill">Explore Linkocial</a>
        </div>
    </div>
</section>
@endsection
