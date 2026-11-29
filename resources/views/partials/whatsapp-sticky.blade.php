<!-- Floating WhatsApp support widget -->
<style>
    .wa-sticky-btn {
        position: fixed;
        right: 25px;
        bottom: 100px;
        width: 60px;
        height: 60px;
        border: 2px solid rgba(255,255,255,.75);
        border-radius: 50%;
        background: linear-gradient(135deg, #16a34a, #25d366);
        color: #fff !important;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 30px;
        box-shadow: 0 8px 24px rgba(37,211,102,.38);
        cursor: pointer;
        z-index: 9999;
        transition: transform .25s ease, box-shadow .25s ease;
    }
    .wa-sticky-btn:hover {
        transform: scale(1.08);
        box-shadow: 0 12px 28px rgba(37,211,102,.5);
    }
    .wa-sticky-btn::after {
        content: '';
        position: absolute;
        inset: -2px;
        border: 2px solid #25d366;
        border-radius: 50%;
        animation: wa-pulse 2s infinite;
        pointer-events: none;
    }
    @keyframes wa-pulse {
        0% { transform: scale(1); opacity: .8; }
        100% { transform: scale(1.55); opacity: 0; }
    }
    .wa-popup-card {
        position: fixed;
        right: 25px;
        bottom: 170px;
        width: min(330px, calc(100vw - 32px));
        box-sizing: border-box;
        padding: 22px;
        border: 1px solid rgba(255,255,255,.14);
        border-radius: 20px;
        background: #1e293b;
        box-shadow: 0 15px 35px rgba(0,0,0,.42);
        z-index: 9998;
        display: none;
        opacity: 0;
        transform: translateY(14px) scale(.97);
        transition: opacity .22s ease, transform .22s ease;
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
    }
    .wa-popup-card.active {
        display: block;
        opacity: 1;
        transform: translateY(0) scale(1);
    }
    .wa-popup-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        margin-bottom: 12px;
        padding-bottom: 12px;
        border-bottom: 1px solid rgba(255,255,255,.12);
    }
    .wa-popup-title {
        margin: 0;
        color: #fff;
        font-size: 16px;
        font-weight: 700;
        display: flex;
        align-items: center;
        gap: 8px;
    }
    .wa-close-btn {
        width: 30px;
        height: 30px;
        flex: 0 0 30px;
        display: flex;
        align-items: center;
        justify-content: center;
        border: 0;
        border-radius: 50%;
        background: rgba(255,255,255,.1);
        color: #e2e8f0;
        cursor: pointer;
    }
    .wa-popup-desc {
        margin: 0 0 18px;
        color: #cbd5e1;
        font-size: 13px;
        line-height: 1.5;
    }
    .wa-action-btn {
        width: 100%;
        min-height: 46px;
        box-sizing: border-box;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 9px;
        margin-bottom: 10px;
        padding: 12px 14px;
        border-radius: 12px;
        font-size: 14px;
        font-weight: 700;
        text-decoration: none !important;
        transition: transform .2s ease, background .2s ease;
    }
    .wa-action-btn:hover { transform: translateY(-2px); }
    .wa-btn-group {
        background: linear-gradient(135deg, #16a34a, #25d366);
        color: #fff !important;
    }
    .wa-btn-chat {
        margin-bottom: 0;
        border: 1px solid rgba(37,211,102,.45);
        background: rgba(37,211,102,.1);
        color: #86efac !important;
    }
    @media (max-width: 480px) {
        .wa-sticky-btn { right: 18px; bottom: 100px; }
        .wa-popup-card { right: 16px; bottom: 170px; }
    }
</style>

@php
    $whatsappGroupUrl = \App\Models\Setting::get('whatsapp_channel_url', 'https://whatsapp.com/channel/0029Vb7Luxi0VycOkiIQlf2O');
    $whatsappChatDigits = preg_replace('/\\D+/', '', (string) \App\Models\Setting::get('whatsapp_chat_number', '+23429481944'));
    $whatsappChatUrl = 'https://wa.me/' . $whatsappChatDigits;
@endphp

<button class="wa-sticky-btn" id="waStickyBtn" type="button"
        title="Contact Linkocial on WhatsApp" aria-label="Open WhatsApp options"
        aria-controls="waPopupCard" aria-expanded="false">
    <i class="fa-brands fa-whatsapp" aria-hidden="true"></i>
</button>

<div class="wa-popup-card" id="waPopupCard" role="dialog" aria-modal="false"
     aria-labelledby="waPopupTitle" aria-hidden="true">
    <div class="wa-popup-header">
        <h5 class="wa-popup-title" id="waPopupTitle">
            <i class="fa-brands fa-whatsapp" style="color:#25d366" aria-hidden="true"></i>
            WhatsApp
        </h5>
        <button class="wa-close-btn" id="waCloseBtn" type="button" aria-label="Close WhatsApp options">
            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
        </button>
    </div>
    <p class="wa-popup-desc">Connect with the Linkocial community or speak with our support team directly.</p>

    <a href="{{ $whatsappGroupUrl }}" target="_blank" rel="noopener noreferrer"
       class="wa-action-btn wa-btn-group">
        <i class="fa-brands fa-whatsapp" aria-hidden="true"></i>
        Join WhatsApp Channel
    </a>
    <a href="{{ $whatsappChatUrl }}" target="_blank" rel="noopener noreferrer"
       class="wa-action-btn wa-btn-chat">
        <i class="fa-solid fa-comments" aria-hidden="true"></i>
        Chat Directly on WhatsApp
    </a>
</div>

<script>
    document.addEventListener('DOMContentLoaded', function () {
        const button = document.getElementById('waStickyBtn');
        const popup = document.getElementById('waPopupCard');
        const close = document.getElementById('waCloseBtn');
        if (!button || !popup) return;

        function setOpen(open) {
            if (open) {
                popup.style.display = 'block';
                popup.setAttribute('aria-hidden', 'false');
                button.setAttribute('aria-expanded', 'true');
                requestAnimationFrame(() => popup.classList.add('active'));
            } else {
                popup.classList.remove('active');
                popup.setAttribute('aria-hidden', 'true');
                button.setAttribute('aria-expanded', 'false');
                window.setTimeout(() => {
                    if (!popup.classList.contains('active')) popup.style.display = 'none';
                }, 230);
            }
        }

        button.addEventListener('click', function (event) {
            event.stopPropagation();
            setOpen(!popup.classList.contains('active'));
        });
        if (close) close.addEventListener('click', function (event) {
            event.stopPropagation();
            setOpen(false);
        });
        document.addEventListener('click', function (event) {
            if (!popup.contains(event.target) && !button.contains(event.target)) setOpen(false);
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') setOpen(false);
        });
    });
</script>
