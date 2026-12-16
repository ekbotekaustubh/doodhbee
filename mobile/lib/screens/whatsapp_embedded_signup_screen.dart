import 'package:flutter/material.dart';
import 'package:flutter_inappwebview/flutter_inappwebview.dart';

class WhatsAppEmbeddedSignupResult {
  final String code;
  final String wabaId;
  final String phoneNumberId;
  final String businessId;

  const WhatsAppEmbeddedSignupResult({
    required this.code,
    required this.wabaId,
    required this.phoneNumberId,
    this.businessId = '',
  });
}

class WhatsAppEmbeddedSignupScreen extends StatefulWidget {
  final String bridgeUrl;

  const WhatsAppEmbeddedSignupScreen({
    super.key,
    required this.bridgeUrl,
  });

  static const List<String> _allowedDomains = [
    'facebook.com',
    'fbcdn.net',
    'fbsbx.com',
    'meta.com',
    'whatsapp.com',
    'accountkit.com',
  ];

  static bool _matchesDomain(String host, String domain) {
    final h = host.toLowerCase();
    final d = domain.toLowerCase();
    return h == d || h.endsWith('.$d');
  }

  /// Allow only the app's hosted bridge origin and Meta/Facebook OAuth domains.
  static bool isAllowedNavigationUri(Uri? uri, Uri bridgeUri) {
    if (uri == null) return false;
    final raw = uri.toString().toLowerCase();
    if (raw == 'about:blank' || raw.startsWith('about:blank#')) {
      return true;
    }

    final host = uri.host.toLowerCase();
    if (host.isEmpty) return false;

    final bridgeHost = bridgeUri.host.toLowerCase();
    final isDevHttpBridge =
        bridgeUri.scheme == 'http' && uri.scheme == 'http' && host == bridgeHost;
    if (uri.scheme != 'https' && !isDevHttpBridge) {
      return false;
    }

    if (host == bridgeHost) {
      return true;
    }

    for (final domain in _allowedDomains) {
      if (_matchesDomain(host, domain)) {
        return true;
      }
    }
    return false;
  }

  /// Verify that a JS bridge callback originates strictly from our hosted bridge page.
  static bool isTrustedBridgeUrl(Uri? currentUrl, Uri bridgeUri) {
    if (currentUrl == null) return false;
    return currentUrl.scheme.toLowerCase() == bridgeUri.scheme.toLowerCase() &&
        currentUrl.host.toLowerCase() == bridgeUri.host.toLowerCase() &&
        currentUrl.path == bridgeUri.path;
  }

  @override
  State<WhatsAppEmbeddedSignupScreen> createState() =>
      _WhatsAppEmbeddedSignupScreenState();
}

class _WhatsAppEmbeddedSignupScreenState
    extends State<WhatsAppEmbeddedSignupScreen> {
  double _progress = 0;
  bool _popupOpen = false;
  BuildContext? _popupDialogContext;
  bool _completed = false;
  late final Uri _bridgeUri = Uri.parse(widget.bridgeUrl);

  final InAppWebViewSettings _webViewSettings = InAppWebViewSettings(
    javaScriptEnabled: true,
    domStorageEnabled: true,
    javaScriptCanOpenWindowsAutomatically: true,
    supportMultipleWindows: true,
    thirdPartyCookiesEnabled: true,
    sharedCookiesEnabled: true,
    mediaPlaybackRequiresUserGesture: false,
  );

  void _closePopupIfOpen() {
    if (_popupOpen && _popupDialogContext != null) {
      final ctx = _popupDialogContext!;
      _popupOpen = false;
      _popupDialogContext = null;
      if (ctx.mounted) {
        Navigator.of(ctx).pop();
      }
    }
  }

  void _handleBridgePayload(dynamic raw) {
    if (!mounted || _completed) return;
    if (raw is! Map) return;

    final map = Map<String, dynamic>.from(raw);
    final status = map['status']?.toString() ?? '';

    if (status == 'success') {
      final code = map['code']?.toString().trim() ?? '';
      final wabaId = map['waba_id']?.toString().trim() ?? '';
      final phoneNumberId = map['phone_number_id']?.toString().trim() ?? '';
      final businessId = map['business_id']?.toString().trim() ?? '';

      if (code.isNotEmpty && wabaId.isNotEmpty && phoneNumberId.isNotEmpty) {
        _completed = true;
        _closePopupIfOpen();
        Navigator.of(context).pop(
          WhatsAppEmbeddedSignupResult(
            code: code,
            wabaId: wabaId,
            phoneNumberId: phoneNumberId,
            businessId: businessId,
          ),
        );
        return;
      }
    }

    if (status == 'cancelled') {
      _closePopupIfOpen();
      Navigator.of(context).pop(null);
      return;
    }

    if (status == 'error') {
      _closePopupIfOpen();
      final msg =
          map['message']?.toString() ?? 'Meta Embedded Signup failed.';
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(msg), backgroundColor: Colors.red),
      );
    }
  }

  Future<NavigationActionPolicy> _onShouldOverrideUrlLoading(
    InAppWebViewController controller,
    NavigationAction navigationAction,
  ) async {
    final uri = navigationAction.request.url;
    if (WhatsAppEmbeddedSignupScreen.isAllowedNavigationUri(uri, _bridgeUri)) {
      return NavigationActionPolicy.ALLOW;
    }
    return NavigationActionPolicy.CANCEL;
  }

  Future<bool> _handleCreateWindow(
    InAppWebViewController controller,
    CreateWindowAction createWindowAction,
  ) async {
    if (!mounted) return false;
    final targetUri = createWindowAction.request.url;
    if (targetUri != null &&
        !WhatsAppEmbeddedSignupScreen.isAllowedNavigationUri(
            targetUri, _bridgeUri)) {
      return false;
    }

    _popupOpen = true;
    showDialog<void>(
      context: context,
      barrierDismissible: false,
      builder: (dialogCtx) {
        _popupDialogContext = dialogCtx;
        return Dialog.fullscreen(
          child: Scaffold(
            appBar: AppBar(
              title: const Text('Meta Facebook Login'),
              leading: IconButton(
                icon: const Icon(Icons.close),
                onPressed: () {
                  _popupOpen = false;
                  _popupDialogContext = null;
                  Navigator.of(dialogCtx).pop();
                },
              ),
            ),
            body: InAppWebView(
              windowId: createWindowAction.windowId,
              initialSettings: _webViewSettings,
              shouldOverrideUrlLoading: _onShouldOverrideUrlLoading,
              onCloseWindow: (_) {
                _closePopupIfOpen();
              },
            ),
          ),
        );
      },
    ).then((_) {
      _popupOpen = false;
      _popupDialogContext = null;
    });

    return true;
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('Connect WhatsApp Business'),
      ),
      body: Column(
        children: [
          if (_progress < 1.0)
            LinearProgressIndicator(value: _progress > 0 ? _progress : null),
          Expanded(
            child: InAppWebView(
              initialUrlRequest: URLRequest(url: WebUri(widget.bridgeUrl)),
              initialSettings: _webViewSettings,
              shouldOverrideUrlLoading: _onShouldOverrideUrlLoading,
              onWebViewCreated: (controller) {
                controller.addJavaScriptHandler(
                  handlerName: 'doodhbeeBridge',
                  callback: (args) async {
                    final currentUrl = await controller.getUrl();
                    if (!WhatsAppEmbeddedSignupScreen.isTrustedBridgeUrl(
                        currentUrl, _bridgeUri)) {
                      return null;
                    }
                    if (args.isNotEmpty) {
                      _handleBridgePayload(args.first);
                    }
                    return null;
                  },
                );
              },
              onProgressChanged: (_, progress) {
                if (!mounted) return;
                setState(() => _progress = progress / 100.0);
              },
              onCreateWindow: _handleCreateWindow,
              onCloseWindow: (_) => _closePopupIfOpen(),
            ),
          ),
        ],
      ),
    );
  }
}
