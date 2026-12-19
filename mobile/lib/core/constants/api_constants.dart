class ApiConstants {
  // Production endpoint for mobile app: https://www.doodhbee.com/api
  static String get defaultBaseUrl {
    return 'https://www.doodhbee.com/api';
  }

  static const String privacyPolicyUrl = 'https://www.doodhbee.com/privacy-policy';

  // Endpoints
  static const String login = '/auth/login';
  static const String register = '/auth/register';
  static const String forgotPassword = '/auth/forgot-password';
  static const String resetPassword = '/auth/reset-password';
  static const String changePassword = '/auth/change-password';
  static const String me = '/auth/me';
  static const String logout = '/auth/logout';

  static const String dashboardStats = '/dashboard/stats';

  static const String products = '/products';

  static const String customers = '/customers';
  static const String routes = '/customers/routes';
  static const String customerSampleCsv = '/customers/sample-csv';
  static const String customerExportCsv = '/customers/export-csv';
  static const String customerImportCsv = '/customers/import';
  static const String deliveryRoutes = '/routes';

  static const String deliveries = '/deliveries';
  static const String deliveryToggle = '/deliveries/toggle';
  static const String deliveryEditQty = '/deliveries/edit-quantity';
  static const String deliveryBulk = '/deliveries/bulk-deliver';
  static const String deliveryMonthFill = '/deliveries/month-fill';
  static const String deliverySummary = '/deliveries/summary';

  static String customerMonthDeliveries(int id) => '/customers/$id/month-deliveries';

  static const String invoices = '/invoices';
  static const String invoiceBatch = '/invoices/generate-batch';
  static const String invoiceSingle = '/invoices/generate-single';

  static const String payments = '/payments';
  static const String settings = '/settings';
  static const String settingsWhatsApp = '/settings/whatsapp';
  static const String settingsWhatsAppMetaConfig = '/settings/whatsapp/meta-config';
  static const String settingsWhatsAppMetaConnect = '/settings/whatsapp/meta-connect';
  static const String settingsWhatsAppMetaSync = '/settings/whatsapp/meta-sync';
  static const String settingsWhatsAppMetaTemplate = '/settings/whatsapp/meta-template';
  static const String settingsWhatsAppMetaDisconnect = '/settings/whatsapp/meta-disconnect';
  static const String settingsWhatsAppTest = '/settings/whatsapp/test';
  static const String subscription = '/subscription';
  static const String staff = '/staff';

  static String whatsappEmbeddedSignupBridgeUrl(String apiBaseUrl) {
    var root = apiBaseUrl.trim().replaceAll(RegExp(r'/+$'), '');
    if (root.endsWith('/api')) {
      root = root.substring(0, root.length - 4);
    } else if (root.endsWith('index.php?r=/api')) {
      root = root.substring(0, root.length - 4);
      return '$root/whatsapp/embedded-signup-bridge';
    }
    return '$root/whatsapp/embedded-signup-bridge';
  }
}
