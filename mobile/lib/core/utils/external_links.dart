import 'package:flutter/material.dart';
import 'package:url_launcher/url_launcher.dart';
import '../constants/api_constants.dart';

/// Opens the public DoodhBee Privacy Policy page in an external browser.
Future<void> openPrivacyPolicy(BuildContext context) async {
  final uri = Uri.parse(ApiConstants.privacyPolicyUrl);
  if (await canLaunchUrl(uri)) {
    await launchUrl(uri, mode: LaunchMode.externalApplication);
    return;
  }

  if (!context.mounted) return;
  ScaffoldMessenger.of(context).showSnackBar(
    const SnackBar(content: Text('Unable to open Privacy Policy URL')),
  );
}
