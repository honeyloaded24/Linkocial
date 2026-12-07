@extends('layouts.app')

@section('header_title', 'Linkocial API v2 Documentation')

@section('content')
<div class="container py-4">
    <div class="premium-card p-4 p-lg-5 mb-4 border-0 shadow-sm">
        <span class="badge bg-primary mb-3">LINKOCIAL PUBLIC API · VERSION 2</span>
        <h1 class="fw-bold mb-3">One API for Linkocial products</h1>
        <p class="text-muted mb-4">Use one authenticated, versioned API to read your account, wallet, product catalogues and order history across Linkocial services.</p>
        <div class="row g-3">
            <div class="col-md-8">
                <label class="form-label small fw-bold text-muted">BASE URL</label>
                <div class="input-group">
                    <input class="form-control font-monospace" id="apiBaseUrl" value="{{ url('/api/v2') }}" readonly>
                    <button class="btn btn-outline-primary" type="button" onclick="navigator.clipboard.writeText(document.getElementById('apiBaseUrl').value)">Copy</button>
                </div>
            </div>
            <div class="col-md-4 d-flex align-items-end">
                <a class="btn btn-primary w-100" href="https://github.com/honeyloaded24/Linkocial/blob/main/docs/public-api-v2.md" target="_blank" rel="noopener">Full API reference</a>
            </div>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-lg-8">
            <div class="premium-card p-4 mb-4 border-0 shadow-sm">
                <h4 class="fw-bold mb-3">Authentication</h4>
                <p class="text-muted">Generate or manage your API key from your Linkocial profile. Send it with every request using a Bearer token.</p>
                <pre class="p-3 rounded bg-dark text-light mb-0"><code>Authorization: Bearer YOUR_LINKOCIAL_API_KEY
Accept: application/json</code></pre>
                <p class="small text-muted mt-3 mb-0">Your account must be active and email-verified. Never send your API key in a URL or expose it in browser-side code.</p>
            </div>

            <div class="premium-card p-4 mb-4 border-0 shadow-sm">
                <h4 class="fw-bold mb-3">Available endpoints</h4>
                <div class="table-responsive">
                    <table class="table table-sm align-middle">
                        <thead><tr><th>Method</th><th>Endpoint</th><th>Purpose</th></tr></thead>
                        <tbody>
                            @foreach ([
                                ['GET', '/', 'API information and resource index'],
                                ['GET', '/account', 'Account details'],
                                ['GET', '/wallet', 'Wallet balance'],
                                ['GET', '/wallet/transactions', 'Wallet ledger history'],
                                ['GET', '/catalog/smm', 'SMM services'],
                                ['GET', '/catalog/digital-logs', 'Digital logs catalogue'],
                                ['GET', '/catalog/ai-tools', 'AI tools catalogue'],
                                ['GET', '/catalog/data-plans', 'VTU data plans'],
                                ['GET', '/catalog/virtual-numbers/countries', 'Virtual-number country catalogue'],
                                ['GET', '/catalog/virtual-numbers/products', 'Virtual-number products by country'],
                                ['GET', '/catalog/virtual-numbers/quote', 'Live virtual-number quote'],
                                ['POST', '/orders/smm', 'Place an SMM order (Idempotency-Key required)'],
                                ['POST', '/orders/virtual-numbers', 'Purchase a virtual number (Idempotency-Key required)'],
                                ['POST', '/orders/vtu', 'Purchase airtime, data, electricity or cable TV (Idempotency-Key required)'],
                                ['POST', '/orders/digital-logs', 'Purchase digital-log products (Idempotency-Key required)'],
                                ['POST', '/orders/ai-tools', 'Purchase AI-tool products (Idempotency-Key required)'],
                                ['GET', '/orders/smm', 'SMM order history'],
                                ['GET', '/orders/virtual-numbers', 'Virtual-number order history'],
                                ['GET', '/orders/vtu', 'VTU order history'],
                                ['GET', '/orders/digital-logs', 'Digital-log order history'],
                                ['GET', '/orders/ai-tools', 'AI-tool order history'],
                            ] as [$method, $path, $purpose])
                                <tr>
                                    <td><span class="badge bg-success">{{ $method }}</span></td>
                                    <td><code>/api/v2{{ $path }}</code></td>
                                    <td>{{ $purpose }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="small text-muted mb-0">Paginated endpoints accept <code>per_page</code> from 1 to 100. Monetary amounts are NGN unless a field says otherwise.</p>
            </div>

            <div class="premium-card p-4 border-0 shadow-sm">
                <h4 class="fw-bold mb-2">Purchase operations</h4>
                <span class="badge bg-warning text-dark mb-3">Some operations not enabled</span>
                <p class="text-muted mb-3">SMM, virtual-number, VTU, digital-log and AI-tool purchases are enabled. Every purchase request requires an Idempotency-Key header. eSIM, gift cards, brand promotion and residential proxies are not exposed as purchasable API products until their production integrations are ready.</p>
                <h6 class="fw-bold">Integration specifications</h6>
                <ul class="mb-0">
                    <li><a href="https://github.com/honeyloaded24/Linkocial/blob/main/docs/public-api-v2/virtual-numbers.md" target="_blank" rel="noopener">Virtual Numbers</a> <span class="text-muted small">(purchase enabled)</span></li>
                    <li><a href="https://github.com/honeyloaded24/Linkocial/blob/main/docs/public-api-v2/vtu.md" target="_blank" rel="noopener">VTU</a> <span class="text-muted small">(purchase enabled)</span></li>
                    <li><a href="https://github.com/honeyloaded24/Linkocial/blob/main/docs/public-api-v2/digital-logs.md" target="_blank" rel="noopener">Digital Logs</a> <span class="text-muted small">(purchase enabled)</span></li>
                    <li><a href="https://github.com/honeyloaded24/Linkocial/blob/main/docs/public-api-v2/ai-tools.md" target="_blank" rel="noopener">AI Tools</a> <span class="text-muted small">(purchase enabled)</span></li>
                </ul>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="premium-card p-4 mb-4 border-0 shadow-sm">
                <h5 class="fw-bold mb-3">API key</h5>
                @auth
                    <p class="text-muted small">Your API key is managed securely from your profile.</p>
                    <a class="btn btn-outline-primary w-100" href="{{ route('profile.index') }}">Manage API key</a>
                @else
                    <p class="text-muted small">Sign in to manage your API key.</p>
                    <a class="btn btn-primary w-100" href="{{ route('login') }}">Sign in</a>
                @endauth
            </div>
            <div class="premium-card p-4 border-0 shadow-sm">
                <h5 class="fw-bold mb-2">Legacy API retired</h5>
                <p class="small text-muted mb-0">The old SMM reseller routes <code>/api/v1</code>, <code>/api</code> and <code>/v1</code> now return HTTP 410. All integrations must migrate to the unified API base URL above.</p>
            </div>
        </div>
    </div>
</div>
@endsection
