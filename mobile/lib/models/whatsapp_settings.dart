import '../core/utils/json_parsers.dart';

class MetaEmbeddedSignupConfig {
  final bool enabled;
  final String appId;
  final String configId;
  final String graphVersion;

  const MetaEmbeddedSignupConfig({
    this.enabled = false,
    this.appId = '',
    this.configId = '',
    this.graphVersion = 'v21.0',
  });

  factory MetaEmbeddedSignupConfig.fromJson(Map<String, dynamic> json) {
    final ver = json['graph_version']?.toString().trim() ?? '';
    return MetaEmbeddedSignupConfig(
      enabled: parseBool(json['enabled']),
      appId: json['app_id']?.toString().trim() ?? '',
      configId: json['config_id']?.toString().trim() ?? '',
      graphVersion: ver.isNotEmpty ? ver : 'v21.0',
    );
  }
}

class WhatsAppSettings {
  final String provider;
  final String? phoneNumberId;
  final bool hasToken;
  final String? tokenPreview;
  final String? wabaId;
  final String? metaBusinessId;
  final String? displayPhone;
  final String? verifiedName;
  final String? qualityRating;
  final String connectionType;
  final String connectionStatus;
  final String? connectedAt;
  final String? templateName;
  final String templateLang;
  final String? templateStatus;
  final String templateHeaderType;

  const WhatsAppSettings({
    this.provider = 'browser',
    this.phoneNumberId,
    this.hasToken = false,
    this.tokenPreview,
    this.wabaId,
    this.metaBusinessId,
    this.displayPhone,
    this.verifiedName,
    this.qualityRating,
    this.connectionType = 'manual',
    this.connectionStatus = 'disconnected',
    this.connectedAt,
    this.templateName,
    this.templateLang = 'en',
    this.templateStatus,
    this.templateHeaderType = 'document',
  });

  bool get isMetaCloud => provider == 'meta_cloud';

  bool get isConnected =>
      connectionStatus == 'connected' &&
      (phoneNumberId != null && phoneNumberId!.trim().isNotEmpty) &&
      hasToken;

  bool get isEmbeddedSignup => connectionType == 'embedded_signup';

  factory WhatsAppSettings.fromJson(Map<String, dynamic> json) {
    String? nullableStr(String key) {
      final v = json[key]?.toString().trim();
      return (v == null || v.isEmpty) ? null : v;
    }

    final tplLang = json['whatsapp_template_lang']?.toString().trim() ?? '';
    final hdrType = json['whatsapp_template_header_type']?.toString().trim() ?? '';

    return WhatsAppSettings(
      provider: nullableStr('whatsapp_provider') ?? 'browser',
      phoneNumberId: nullableStr('whatsapp_phone_number_id'),
      hasToken: parseBool(json['whatsapp_has_token']),
      tokenPreview: nullableStr('whatsapp_token_preview'),
      wabaId: nullableStr('whatsapp_waba_id'),
      metaBusinessId: nullableStr('whatsapp_meta_business_id'),
      displayPhone: nullableStr('whatsapp_display_phone'),
      verifiedName: nullableStr('whatsapp_verified_name'),
      qualityRating: nullableStr('whatsapp_quality_rating')?.toUpperCase(),
      connectionType: nullableStr('whatsapp_connection_type') ?? 'manual',
      connectionStatus: nullableStr('whatsapp_connection_status') ?? 'disconnected',
      connectedAt: nullableStr('whatsapp_connected_at'),
      templateName: nullableStr('whatsapp_template_name'),
      templateLang: tplLang.isNotEmpty ? tplLang : 'en',
      templateStatus: nullableStr('whatsapp_template_status')?.toUpperCase(),
      templateHeaderType: hdrType.isNotEmpty ? hdrType : 'document',
    );
  }
}
