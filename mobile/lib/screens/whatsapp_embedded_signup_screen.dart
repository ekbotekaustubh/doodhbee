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

  Future<bool> _handleCreateWindow(
    InAppWebViewController controller,
    CreateWindowAction createWindowAction,
  ) async {
    if (!mounted) return false;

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
              onWebViewCreated: (controller) {
                controller.addJavaScriptHandler(
                  handlerName: 'doodhbeeBridge',
                  callback: (args) {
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
