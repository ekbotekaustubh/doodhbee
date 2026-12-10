<!DOCTYPE html>
<html lang="en" class="h-full bg-slate-50">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title ?? 'Privacy Policy - DoodhBee') ?></title>
    <link rel="icon" type="image/x-icon" href="<?= asset('public/favicon.ico') ?>">
    <link rel="icon" type="image/png" sizes="32x32" href="<?= asset('public/favicon-32x32.png') ?>">
    <link rel="icon" type="image/png" sizes="16x16" href="<?= asset('public/favicon-16x16.png') ?>">
    <link rel="apple-touch-icon" sizes="180x180" href="<?= asset('public/apple-touch-icon.png') ?>">
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-full bg-slate-50 text-slate-800 antialiased flex flex-col">
    <!-- Header -->
    <header class="bg-slate-900 text-white border-b border-slate-800">
        <div class="max-w-4xl mx-auto px-4 py-4 flex items-center justify-between gap-4">
            <a href="<?= url('/') ?>" class="flex items-center gap-3 group">
                <img src="<?= asset('public/assets/images/logo/doodhbee-icon-rounded.png') ?>" alt="DoodhBee" class="w-9 h-9 rounded-xl shadow border border-amber-400/30 object-cover">
                <div>
                    <div class="text-base font-black tracking-tight flex items-center gap-2">
                        <span>DoodhBee</span>
                        <span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-amber-500/20 text-amber-300 border border-amber-500/30">SaaS</span>
                    </div>
                    <div class="text-[11px] text-slate-400">Shri Ram Open Source Technologies</div>
                </div>
            </a>

            <div class="flex items-center gap-2">
                <?php if (\App\Core\Auth::isTenant()): ?>
                    <a href="<?= url('/') ?>" class="px-3.5 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-xs font-bold transition">
                        ← Back to Dashboard
                    </a>
                <?php else: ?>
                    <a href="<?= url('/login') ?>" class="px-3.5 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-xs font-bold transition">
                        Sign In
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <!-- Main Content -->
    <main class="flex-1 max-w-4xl w-full mx-auto px-4 py-8 md:py-12">
        <article class="bg-white rounded-3xl border border-slate-200 shadow-sm p-6 md:p-10 space-y-8">
            <div class="border-b border-slate-100 pb-6">
                <span class="inline-block text-[11px] font-black uppercase tracking-wider px-3 py-1 rounded-full bg-blue-50 text-blue-700 border border-blue-200 mb-3">
                    Legal &amp; Privacy
                </span>
                <h1 class="text-2xl md:text-3xl font-black text-slate-900">Privacy Policy</h1>
                <p class="text-xs text-slate-500 mt-2">
                    Effective Date: <strong>December 10, 2026</strong> • Last Updated: <strong>December 10, 2026</strong>
                </p>
                <p class="text-sm text-slate-600 mt-4 leading-relaxed">
                    This Privacy Policy describes how <strong>Shri Ram Open Source Technologies</strong> ("we", "our", or "us") collects, uses, stores, and protects information when you use the <strong>DoodhBee</strong> web platform and mobile application ("DoodhBee" or the "Service").
                </p>
            </div>

            <section class="space-y-2.5">
                <h2 class="text-lg font-black text-slate-900">1. Company &amp; Contact Information</h2>
                <p class="text-sm text-slate-600 leading-relaxed">
                    DoodhBee is operated by <strong>Shri Ram Open Source Technologies</strong>, Maharashtra, India. If you have questions about this Privacy Policy or wish to exercise your privacy rights, contact us at:
                </p>
                <ul class="text-sm text-slate-700 space-y-1 bg-slate-50 border border-slate-200 rounded-2xl p-4">
                    <li><strong>Email:</strong> <a href="mailto:hello@doodhbee.com" class="text-blue-600 font-semibold hover:underline">hello@doodhbee.com</a></li>
                    <li><strong>Phone:</strong> <a href="tel:+918623969526" class="text-blue-600 font-semibold hover:underline">+91 8623969526</a></li>
                </ul>
            </section>

            <section class="space-y-3">
                <h2 class="text-lg font-black text-slate-900">2. Information We Collect</h2>
                <div class="space-y-3 text-sm text-slate-600 leading-relaxed">
                    <div>
                        <h3 class="font-bold text-slate-800">a) Dairy Account &amp; Business Details</h3>
                        <p>When a dairy business registers or configures its account, we collect business/dairy name, owner name, phone number, email address, encrypted password, optional GST/tax registration details, UPI ID/QR details, and staff or delivery rider accounts created by the business.</p>
                    </div>
                    <div>
                        <h3 class="font-bold text-slate-800">b) Customer &amp; Delivery Records (Managed by Dairy Tenants)</h3>
                        <p>Dairy businesses using DoodhBee store information about their customers, including customer names, phone/WhatsApp numbers, delivery addresses, route assignments, milk/product subscriptions, vacation/leave schedules, daily delivery quantities, monthly invoices, and payment/ledger entries.</p>
                    </div>
                    <div>
                        <h3 class="font-bold text-slate-800">c) Mobile App &amp; Device Permissions</h3>
                        <p>The DoodhBee Android/iOS app stores authentication tokens securely (using Android KeyStore / iOS Keychain) and caches delivery run-sheets locally in SQLite to support offline field deliveries. The app uses:</p>
                        <ul class="list-disc pl-5 mt-1 space-y-1">
                            <li><strong>Network / Connectivity Access:</strong> To synchronize offline delivery entries once internet access returns.</li>
                            <li><strong>Bluetooth Access:</strong> Solely to pair and print receipts on 58mm/80mm ESC/POS thermal printers (never used for location tracking).</li>
                            <li><strong>Phone / External App Intents:</strong> To open your phone dialer, UPI apps, or WhatsApp when you tap to call a customer or share an invoice.</li>
                        </ul>
                    </div>
                    <div>
                        <h3 class="font-bold text-slate-800">d) Web Session &amp; Technical Logs</h3>
                        <p>On the web app, we use essential session cookies for authentication and CSRF protection, as well as server and webhook logs for reliability, abuse prevention, and troubleshooting.</p>
                    </div>
                </div>
            </section>

            <section class="space-y-2.5">
                <h2 class="text-lg font-black text-slate-900">3. How We Use Information</h2>
                <ul class="list-disc pl-5 text-sm text-slate-600 space-y-1.5 leading-relaxed">
                    <li>Provide daily delivery tracking, zero-dispute billing, monthly PDF invoices, UPI QR payment collection, and customer ledger reporting.</li>
                    <li>Deliver customer invoices and payment updates via WhatsApp or Email when triggered by the dairy business.</li>
                    <li>Process SaaS subscription upgrades, quota management, and GST tax invoices.</li>
                    <li>Maintain platform security, prevent unauthorized access, and resolve support requests.</li>
                </ul>
            </section>

            <section class="space-y-3">
                <h2 class="text-lg font-black text-slate-900">4. Third-Party Services &amp; Data Sharing</h2>
                <p class="text-sm text-slate-600 leading-relaxed">
                    We <strong>do not sell, rent, or trade</strong> personal data or customer lists to advertisers or data brokers. Data is shared only with service providers necessary to operate requested features:
                </p>
                <ul class="list-disc pl-5 text-sm text-slate-600 space-y-1.5 leading-relaxed">
                    <li><strong>Meta WhatsApp Cloud API:</strong> When a dairy business enables Meta Cloud API in Settings, recipient phone numbers, invoice summaries, and invoice PDF links are transmitted to Meta Platforms' Graph API solely to deliver the requested WhatsApp messages and documents.</li>
                    <li><strong>Razorpay Payment Gateway:</strong> SaaS subscription payments are processed via Razorpay. DoodhBee does not store full debit/credit card or net-banking credentials.</li>
                    <li><strong>Legal Compliance:</strong> Information may be disclosed if required by applicable law, court order, or statutory tax regulations.</li>
                </ul>
            </section>

            <section class="space-y-2.5">
                <h2 class="text-lg font-black text-slate-900">5. Data Security &amp; Retention</h2>
                <p class="text-sm text-slate-600 leading-relaxed">
                    We implement multi-tenant data isolation, HTTPS/TLS encryption in transit, hashed passwords, CSRF/rate-limit protections, and HMAC token-verified public invoice PDF links. Data is retained while your dairy account remains active or as required by applicable accounting and GST tax laws.
                </p>
            </section>

            <section class="space-y-2.5">
                <h2 class="text-lg font-black text-slate-900">6. Your Rights &amp; Data Deletion Requests</h2>
                <p class="text-sm text-slate-600 leading-relaxed">
                    Dairy account owners and end customers may request access to, correction of, export of, or deletion of their personal data at any time:
                </p>
                <ul class="list-disc pl-5 text-sm text-slate-600 space-y-1.5 leading-relaxed">
                    <li><strong>End Customers of a Dairy:</strong> Please contact your dairy supplier directly, or email us with your registered phone number and dairy name.</li>
                    <li><strong>Dairy Account Owners &amp; App Users:</strong> Email <a href="mailto:hello@doodhbee.com" class="text-blue-600 font-semibold hover:underline">hello@doodhbee.com</a> or call <a href="tel:+918623969526" class="text-blue-600 font-semibold hover:underline">+91 8623969526</a> with the subject <em>"Data Deletion Request"</em> and your registered phone number/email. Verified deletion requests are processed within 7 business days, subject to statutory GST/billing record retention obligations.</li>
                </ul>
            </section>

            <section class="space-y-2.5">
                <h2 class="text-lg font-black text-slate-900">7. Children's Privacy &amp; Policy Updates</h2>
                <p class="text-sm text-slate-600 leading-relaxed">
                    DoodhBee is a business management platform intended for adults and dairy businesses and is not directed to individuals under 18 years of age. We may update this Privacy Policy periodically; any updates will be posted on this page with an updated "Last Updated" date.
                </p>
            </section>
        </article>
    </main>

    <footer class="border-t border-slate-200 bg-white py-5 px-4 text-center text-xs text-slate-500">
        © <?= date('Y') ?> <strong class="text-slate-700">Shri Ram Open Source Technologies</strong> •
        <a href="<?= url('/privacy-policy') ?>" class="text-blue-600 hover:underline font-semibold">Privacy Policy</a> •
        <a href="mailto:hello@doodhbee.com" class="hover:underline">hello@doodhbee.com</a>
    </footer>
</body>
</html>
