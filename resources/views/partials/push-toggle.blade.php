{{-- "Allow notifications on this device" — Web Push for the installed app. Hidden where the browser can't do it. --}}
@if (\App\Services\WebPush::configured())
    <button type="button" class="btn btn-sm {{ ($compact ?? false) ? 'btn-link p-0 small' : 'btn-outline-primary' }} d-none" data-push-toggle
        data-on="{{ __('Notifications on this device: on') }}" data-off="{{ __('Allow notifications on this device') }}"
        data-blocked="{{ __('Notifications are blocked in this browser\'s settings.') }}"><i class="fas fa-mobile-alt"></i> <span></span></button>
    @once
    @push('scripts')
    <script>
    (function () {
        const key = @js(config('billtrix.push.public_key'));
        const urls = { sub: @js(route('push.subscribe')), unsub: @js(route('push.unsubscribe')) };
        if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) return;
        const toBytes = (b64) => { const s = atob((b64 + '='.repeat((4 - b64.length % 4) % 4)).replace(/-/g, '+').replace(/_/g, '/')); return Uint8Array.from(s, (c) => c.charCodeAt(0)); };
        const csrf = document.querySelector('meta[name=csrf-token]').content;
        const send = (url, method, body) => fetch(url, { method, headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' }, body: JSON.stringify(body) });
        const $buttons = () => document.querySelectorAll('[data-push-toggle]');
        function paint(on) {
            $buttons().forEach((b) => {
                b.classList.remove('d-none');
                b.querySelector('span').textContent = Notification.permission === 'denied' ? b.dataset.blocked : (on ? b.dataset.on : b.dataset.off);
                b.dataset.state = on ? 'on' : 'off';
            });
        }
        navigator.serviceWorker.ready.then(async (reg) => {
            paint(!!(await reg.pushManager.getSubscription()));
            document.addEventListener('click', async (e) => {
                const b = e.target.closest('[data-push-toggle]');
                if (!b) return;
                e.preventDefault();
                const current = await reg.pushManager.getSubscription();
                if (current) { await send(urls.unsub, 'DELETE', { endpoint: current.endpoint }); await current.unsubscribe(); paint(false); return; }
                if (await Notification.requestPermission() !== 'granted') { paint(false); return; }
                const sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: toBytes(key) });
                const res = await send(urls.sub, 'POST', sub.toJSON());
                paint(res.ok);
            });
        });
    })();
    </script>
    @endpush
    @endonce
@endif
