<!DOCTYPE html>
<html lang="en" class="h-full bg-slate-50">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title><?= e($title ?? 'Connect WhatsApp Business - DoodhBee') ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-full bg-slate-50 text-slate-900 flex items-center justify-center p-4">
<?php
    $appId = (string)($metaConfig['app_id'] ?? '');
    $configId = (string)($metaConfig['config_id'] ?? '');
    $graphVersion = (string)($metaConfig['graph_version'] ?? 'v21.0');
    $enabled = !empty($metaConfig['enabled']) && $appId !== '' && $configId !== '';
?>
    <div class="w-full max-w-md bg-white rounded-3xl border border-slate-200 shadow-sm p-6 space-y-5">
        <div class="flex items-center gap-3">
            <div class="w-11 h-11 rounded-2xl bg-emerald-100 text-emerald-700 flex items-center justify-center text-2xl">
                💬
            </div>
            <div>
                <h1 class="text-base font-black text-slate-900">Connect WhatsApp Business</h1>
                <p class="text-xs text-slate-500">DoodhBee Meta Embedded Signup</p>
            </div>
        </div>

        <p class="text-xs text-slate-600 leading-relaxed">
            Sign in with your Facebook account to create or select your WhatsApp Business Account (WABA) and verify your dairy's phone number.
        </p>

        <div id="statusBox" class="hidden p-3.5 rounded-2xl border text-xs font-semibold"></div>

        <?php if (!$enabled): ?>
            <div class="p-3.5 rounded-2xl bg-amber-50 border border-amber-200 text-amber-900 text-xs font-semibold">
                Meta App credentials are not configured on the server yet. Please contact support or use Manual Credentials in Settings.
            </div>
        <?php else: ?>
            <button id="connectBtn" type="button" onclick="startEmbeddedSignup()"
                    class="w-full py-3.5 px-4 rounded-2xl bg-[#1877F2] hover:bg-[#166FE5] text-white text-sm font-black shadow-md transition disabled:opacity-50">
                Continue with Facebook
            </button>
        <?php endif; ?>

        <button type="button" onclick="notifyFlutter({ status: 'cancelled', message: 'Closed by user' })"
                class="w-full py-2.5 px-4 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold transition">
            Cancel &amp; Go Back
        </button>
    </div>

    <script>
        const META_CFG = <?= json_encode([
            'enabled' => $enabled,
            'appId' => $appId,
            'configId' => $configId,
            'graphVersion' => $graphVersion,
        ], JSON_UNESCAPED_SLASHES) ?>;

        let sdkReady = false;
        let oauthCode = null;
        let signupSession = null;
        let dispatched = false;

        function setStatus(msg, isError) {
            const box = document.getElementById('statusBox');
            if (!box) return;
            box.textContent = msg;
            box.className = 'p-3.5 rounded-2xl border text-xs font-semibold ' + (isError
                ? 'bg-rose-50 border-rose-200 text-rose-800'
                : 'bg-emerald-50 border-emerald-200 text-emerald-800');
        }

        function notifyFlutter(payload) {
            try {
                if (window.flutter_inappwebview && typeof window.flutter_inappwebview.callHandler === 'function') {
                    window.flutter_inappwebview.callHandler('doodhbeeBridge', payload);
                    return;
                }
            } catch (e) {}

            try {
                if (window.DoodhBeeBridge && typeof window.DoodhBeeBridge.postMessage === 'function') {
                    window.DoodhBeeBridge.postMessage(JSON.stringify(payload));
                    return;
                }
            } catch (e) {}

            try {
                if (window.parent && window.parent !== window) {
                    window.parent.postMessage({ type: 'DOODHBEE_MOBILE_BRIDGE', payload: payload }, '*');
                }
            } catch (e) {}
        }

        function tryDispatch() {
            if (dispatched || !oauthCode || !signupSession) return;
            dispatched = true;
            setStatus('Authorization complete! Linking your WhatsApp Business Account...', false);
            notifyFlutter({
                status: 'success',
                code: oauthCode,
                waba_id: signupSession.waba_id || '',
                phone_number_id: signupSession.phone_number_id || '',
                business_id: signupSession.business_id || '',
            });
        }

        window.addEventListener('message', function (event) {
            if (event.origin !== 'https://www.facebook.com' && event.origin !== 'https://web.facebook.com') {
                return;
            }
            let data = event.data;
            if (typeof data === 'string') {
                try { data = JSON.parse(data); } catch (e) { return; }
            }
            if (!data || data.type !== 'WA_EMBEDDED_SIGNUP') return;

            if (data.event === 'FINISH' || data.event === 'FINISH_ONLY_WABA' || data.event === 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING') {
                signupSession = data.data || {};
                tryDispatch();
            } else if (data.event === 'CANCEL') {
                const step = data.data && data.data.current_step ? ' at ' + data.data.current_step : '';
                const msg = 'Embedded Signup cancelled' + step + '.';
                setStatus(msg, true);
                notifyFlutter({ status: 'cancelled', message: msg });
            } else if (data.event === 'ERROR') {
                const msg = (data.data && data.data.error_message) || 'Meta Embedded Signup reported an error.';
                setStatus(msg, true);
                notifyFlutter({ status: 'error', message: msg });
            }
        });

        function loadSdk() {
            if (sdkReady && window.FB) return Promise.resolve();
            return new Promise(function (resolve, reject) {
                window.fbAsyncInit = function () {
                    window.FB.init({
                        appId: META_CFG.appId,
                        autoLogAppEvents: true,
                        xfbml: false,
                        version: META_CFG.graphVersion || 'v21.0',
                    });
                    sdkReady = true;
                    resolve();
                };
                if (document.getElementById('facebook-jssdk')) {
                    if (window.FB) window.fbAsyncInit();
                    return;
                }
                const js = document.createElement('script');
                js.id = 'facebook-jssdk';
                js.src = 'https://connect.facebook.net/en_US/sdk.js';
                js.async = true;
                js.defer = true;
                js.onerror = function () {
                    reject(new Error('Could not load Meta Facebook SDK. Check internet connection.'));
                };
                document.head.appendChild(js);
            });
        }

        async function startEmbeddedSignup() {
            if (!META_CFG.enabled) {
                setStatus('Meta App is not configured.', true);
                return;
            }
            const btn = document.getElementById('connectBtn');
            if (btn) btn.disabled = true;
            oauthCode = null;
            signupSession = null;
            dispatched = false;
            setStatus('Opening Meta WhatsApp signup...', false);

            try {
                await loadSdk();
            } catch (err) {
                if (btn) btn.disabled = false;
                setStatus(err.message || 'Failed to initialize Meta SDK.', true);
                return;
            }

            window.FB.login(function (response) {
                if (response && response.authResponse && response.authResponse.code) {
                    oauthCode = response.authResponse.code;
                    tryDispatch();
                    setTimeout(function () {
                        if (!dispatched) {
                            if (btn) btn.disabled = false;
                            const msg = 'Authorization received, but WhatsApp account details were not returned. Please retry.';
                            setStatus(msg, true);
                            notifyFlutter({ status: 'error', message: msg });
                        }
                    }, 6000);
                } else {
                    if (btn) btn.disabled = false;
                    const msg = 'Facebook login was cancelled or did not return an authorization code.';
                    setStatus(msg, true);
                }
            }, {
                config_id: META_CFG.configId,
                response_type: 'code',
                override_default_response_type: true,
                extras: {
                    setup: {},
                    featureType: '',
                    sessionInfoVersion: '3',
                },
            });
        }
    </script>
</body>
</html>
