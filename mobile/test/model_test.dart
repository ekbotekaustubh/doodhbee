import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:doodhbee_mobile/models/delivery_item.dart';
import 'package:doodhbee_mobile/models/customer.dart';
import 'package:doodhbee_mobile/models/delivery_route.dart';
import 'package:doodhbee_mobile/models/invoice.dart';
import 'package:doodhbee_mobile/models/product.dart';
import 'package:doodhbee_mobile/models/additional_charge.dart';
import 'package:doodhbee_mobile/models/ledger_entry.dart';
import 'package:doodhbee_mobile/models/staff_member.dart';
import 'package:doodhbee_mobile/models/whatsapp_settings.dart';
import 'package:doodhbee_mobile/core/api/api_client.dart';
import 'package:doodhbee_mobile/core/constants/api_constants.dart';
import 'package:doodhbee_mobile/screens/whatsapp_embedded_signup_screen.dart';
import 'package:doodhbee_mobile/core/theme/app_theme.dart';

void main() {
  group('DeliveryItem Model Tests', () {
    test('Zero-Charge Rule: Skipped or Leave status preserves zero quantity', () {
      final item = DeliveryItem(
        customerId: 10,
        customerName: 'Aarav Sharma',
        customerPhone: '9876543210',
        address: 'Flat 101',
        routeName: 'Sector 4',
        productId: 1,
        productName: 'Cow Milk',
        unit: 'L',
        deliveryDate: '2026-11-07',
        shift: 'morning',
        quantity: 0.0,
        status: 'skipped',
        notes: 'Door locked',
        isOnLeave: false,
        synced: true,
      );

      expect(item.quantity, 0.0);
      expect(item.status, 'skipped');

      final map = item.toMap();
      expect(map['quantity'], 0.0);
      expect(map['status'], 'skipped');
    });

    test('CopyWith updates fields accurately for offline sync', () {
      final original = DeliveryItem(
        customerId: 10,
        customerName: 'Aarav Sharma',
        customerPhone: '9876543210',
        address: 'Flat 101',
        routeName: 'Sector 4',
        productId: 1,
        productName: 'Cow Milk',
        unit: 'L',
        deliveryDate: '2026-11-07',
        shift: 'morning',
        quantity: 1.0,
        status: 'pending',
        notes: '',
        isOnLeave: false,
        synced: true,
      );

      final updated = original.copyWith(
        status: 'delivered',
        quantity: 2.5,
        synced: false,
      );

      expect(updated.status, 'delivered');
      expect(updated.quantity, 2.5);
      expect(updated.synced, false);
      expect(updated.customerName, 'Aarav Sharma');
    });
  });

  group('Customer Model Tests', () {
    test('Deserializes Customer with product subscriptions and routeId', () {
      final json = {
        'id': 1,
        'route_id': 5,
        'name': 'Rahul Verma',
        'phone': '9876512345',
        'address': 'B-12 Anand Vihar',
        'route_name': 'Route 1',
        'status': 'active',
        'opening_balance': '750.50',
        'opening_balance_note': 'Half bill pending from Nov',
        'balance_due': '750.50',
        'subscriptions': [
          {
            'product_name': 'Cow Milk',
            'product_code': 'cow',
            'default_quantity': 2.0,
            'custom_rate': 65.0,
            'shift': 'morning',
          },
          {
            'product_name': 'Buffalo Milk',
            'product_code': 'buffalo',
            'default_quantity': 1.0,
            'custom_rate': null,
            'shift': 'evening',
          }
        ]
      };

      final customer = Customer.fromJson(json);
      expect(customer.id, 1);
      expect(customer.routeId, 5);
      expect(customer.routeName, 'Route 1');
      expect(customer.name, 'Rahul Verma');
      expect(customer.openingBalance, 750.5);
      expect(customer.openingBalanceNote, 'Half bill pending from Nov');
      expect(customer.balanceDue, 750.5);
      expect(customer.subscriptions.length, 2);
      expect(customer.subscriptions[0].productName, 'Cow Milk');
      expect(customer.subscriptions[0].defaultQuantity, 2.0);
      expect(customer.subscriptions[1].customRate, isNull);
    });
  });

  group('DeliveryRoute Model Tests', () {
    test('Deserializes DeliveryRoute and flags default route correctly', () {
      final json = {
        'id': 1,
        'tenant_id': 1,
        'name': 'Main Route',
        'description': 'Default primary delivery route',
        'sort_order': 1,
        'is_active': 1,
        'customer_count': 12,
        'active_customer_count': 10,
        'is_default': true,
      };

      final route = DeliveryRoute.fromJson(json);
      expect(route.id, 1);
      expect(route.name, 'Main Route');
      expect(route.isDefault, true);
      expect(route.isActive, true);
      expect(route.customerCount, 12);
      expect(route.activeCustomerCount, 10);
    });

    test('Custom non-default DeliveryRoute', () {
      final json = {
        'id': 8,
        'tenant_id': 1,
        'name': 'Sector 4 Express',
        'description': 'Towers 1-6 morning route',
        'sort_order': 2,
        'is_active': 0,
        'customer_count': 3,
        'active_customer_count': 3,
        'is_default': false,
      };

      final route = DeliveryRoute.fromJson(json);
      expect(route.id, 8);
      expect(route.name, 'Sector 4 Express');
      expect(route.isDefault, false);
      expect(route.isActive, false);
      expect(route.customerCount, 3);
    });
  });

  group('Invoice Model Tests', () {
    test('Deserializes Invoice and calculates payment status correctly', () {
      final json = {
        'id': 101,
        'customer_id': 1,
        'customer_name': 'Rahul Verma',
        'customer_phone': '9876512345',
        'billing_month': 11,
        'billing_year': 2026,
        'total_units': 60.0,
        'milk_subtotal': 3600.0,
        'additional_charges_total': 50.0,
        'tax_amount': 180.0,
        'final_amount': 3830.0,
        'paid_amount': 3830.0,
        'payment_status': 'paid',
      };

      final invoice = Invoice.fromJson(json);
      expect(invoice.id, 101);
      expect(invoice.isPaid, true);
      expect(invoice.finalAmount, 3830.0);
    });
  });

  group('AppTheme Tests', () {
    test('AppTheme light theme initializes with Material 3 and legible white TabBar', () {
      final theme = AppTheme.lightTheme;
      expect(theme.useMaterial3, true);
      expect(theme.colorScheme.primary, AppTheme.primaryBlue);
      expect(theme.tabBarTheme.labelColor, Colors.white);
      expect(theme.tabBarTheme.unselectedLabelColor, Colors.white70);
      expect(theme.tabBarTheme.indicatorColor, Colors.white);
    });
  });

  group('Product Model Tests', () {
    test('Deserializes and serializes Product correctly', () {
      final json = {
        'id': 5,
        'name': 'Paneer',
        'code': 'paneer',
        'unit': 'kg',
        'default_rate': 340.0,
        'sort_order': 3,
        'is_active': 1,
      };

      final product = Product.fromJson(json);
      expect(product.id, 5);
      expect(product.name, 'Paneer');
      expect(product.unit, 'kg');
      expect(product.defaultRate, 340.0);
      expect(product.isActive, true);

      final map = product.toJson();
      expect(map['code'], 'paneer');
      expect(map['is_active'], 1);
    });
  });

  group('AdditionalCharge Model Tests', () {
    test('Deserializes and formats charge types correctly', () {
      final json = {
        'id': 2,
        'charge_name': 'Monthly Delivery Fee',
        'charge_type': 'flat_monthly',
        'amount': 50.0,
        'is_taxable': 1,
        'is_active': 1,
      };

      final charge = AdditionalCharge.fromJson(json);
      expect(charge.id, 2);
      expect(charge.chargeName, 'Monthly Delivery Fee');
      expect(charge.amount, 50.0);
      expect(charge.isTaxable, true);
      expect(charge.formattedChargeType, 'Flat Monthly');
    });
  });

  group('LedgerEntry Model Tests', () {
    test('Deserializes invoice and payment entries with running balance', () {
      final invoiceJson = {
        'id': 10,
        'type': 'invoice',
        'date': '2026-11-01',
        'description': 'Milk Invoice for October 2026',
        'debit': 1800.0,
        'credit': 0.0,
        'status': 'unpaid',
        'balance_after': 1800.0,
      };

      final entry = LedgerEntry.fromJson(invoiceJson);
      expect(entry.isOpeningBalance, false);
      expect(entry.isInvoice, true);
      expect(entry.isPayment, false);
      expect(entry.debit, 1800.0);
      expect(entry.balanceAfter, 1800.0);

      final openingEntry = LedgerEntry.fromJson({
        'id': 0,
        'type': 'opening_balance',
        'date': '2026-11-01',
        'description': 'Opening / Previous Pending Balance (Nov half bill)',
        'debit': 750.0,
        'credit': 0.0,
        'status': 'opening',
        'balance_after': 750.0,
      });
      expect(openingEntry.isOpeningBalance, true);
      expect(openingEntry.isInvoice, false);
      expect(openingEntry.isPayment, false);
      expect(openingEntry.debit, 750.0);
    });
  });

  group('StaffMember Model Tests', () {
    test('Deserializes StaffMember with role and route assignment correctly', () {
      final json = {
        'id': 7,
        'tenant_id': 1,
        'name': 'Raju Rider',
        'phone': '9876543210',
        'email': 'raju@doodhbee.com',
        'role': 'delivery',
        'assigned_route_id': 3,
        'assigned_route_name': 'Morning Line 1',
        'is_active': 1,
        'created_at': '2026-11-22 10:00:00',
      };

      final staff = StaffMember.fromJson(json);
      expect(staff.id, 7);
      expect(staff.tenantId, 1);
      expect(staff.name, 'Raju Rider');
      expect(staff.phone, '9876543210');
      expect(staff.email, 'raju@doodhbee.com');
      expect(staff.role, 'delivery');
      expect(staff.isDelivery, true);
      expect(staff.isAdmin, false);
      expect(staff.assignedRouteId, 3);
      expect(staff.assignedRouteName, 'Morning Line 1');
      expect(staff.isActive, true);

      final map = staff.toJson();
      expect(map['role'], 'delivery');
      expect(map['is_active'], 1);
      expect(map['assigned_route_id'], 3);
    });

    test('ApiConstants.staff endpoint is defined', () {
      expect(ApiConstants.staff, '/staff');
    });
  });

  group('ApiConstants Configuration Tests', () {
    test('Production defaultBaseUrl matches https://www.doodhbee.com/api', () {
      expect(ApiConstants.defaultBaseUrl, 'https://www.doodhbee.com/api');
    });

    test('Month-fill and customer month-deliveries endpoints are defined', () {
      expect(ApiConstants.deliveryMonthFill, '/deliveries/month-fill');
      expect(ApiConstants.customerMonthDeliveries(42), '/customers/42/month-deliveries');
      expect(ApiConstants.customerSampleCsv, '/customers/sample-csv');
      expect(ApiConstants.customerExportCsv, '/customers/export-csv');
      expect(ApiConstants.customerImportCsv, '/customers/import');
    });
  });

  group('String-encoded MySQL Numeric Parsing Tests', () {
    test('Parses string-encoded DECIMAL and SUM fields safely without TypeError', () {
      final prod = Product.fromJson({
        'id': '1',
        'name': 'Cow Milk',
        'code': 'cow',
        'unit': 'L',
        'default_rate': '65.00',
        'sort_order': '1',
        'is_active': '1',
      });
      expect(prod.id, 1);
      expect(prod.defaultRate, 65.0);
      expect(prod.isActive, true);

      final charge = AdditionalCharge.fromJson({
        'id': '3',
        'charge_name': 'Bottle Fee',
        'charge_type': 'flat_monthly',
        'amount': '50.00',
        'is_taxable': '1',
        'is_active': '1',
      });
      expect(charge.id, 3);
      expect(charge.amount, 50.0);
      expect(charge.isTaxable, true);

      final route = DeliveryRoute.fromJson({
        'id': '2',
        'tenant_id': '1',
        'name': 'North Route',
        'sort_order': '2',
        'is_active': '1',
        'customer_count': '5',
        'active_customer_count': '4',
      });
      expect(route.id, 2);
      expect(route.customerCount, 5);
      expect(route.activeCustomerCount, 4);

      final invoice = Invoice.fromJson({
        'id': '9',
        'customer_id': '4',
        'customer_name': 'Aarav',
        'billing_month': '12',
        'billing_year': '2026',
        'total_units': '30.50',
        'milk_subtotal': '1950.00',
        'tax_amount': '97.50',
        'additional_charges_total': '50.00',
        'previous_balance': '200.00',
        'final_amount': '2297.50',
        'paid_amount': '500.00',
        'balance_due': '1797.50',
        'payment_status': 'partial',
      });
      expect(invoice.id, 9);
      expect(invoice.isPartial, true);
      expect(invoice.previousBalance, 200.0);
      expect(invoice.balanceDue, 1797.5);
    });
  });

  group('WhatsApp Embedded Signup Model & Endpoint Tests', () {
    test('Parses WhatsAppSettings and MetaEmbeddedSignupConfig safely', () {
      final wa = WhatsAppSettings.fromJson({
        'whatsapp_provider': 'meta_cloud',
        'whatsapp_phone_number_id': '998877665544332',
        'whatsapp_has_token': true,
        'whatsapp_token_preview': 'EAAG••••••••4321',
        'whatsapp_waba_id': '554433221100998',
        'whatsapp_display_phone': '+91 98765 43210',
        'whatsapp_verified_name': 'Krishna Dairy',
        'whatsapp_quality_rating': 'green',
        'whatsapp_connection_type': 'embedded_signup',
        'whatsapp_connection_status': 'connected',
        'whatsapp_template_name': 'doodhbee_monthly_bill',
        'whatsapp_template_lang': 'en',
        'whatsapp_template_status': 'approved',
        'whatsapp_template_header_type': 'document',
      });

      expect(wa.isMetaCloud, true);
      expect(wa.isConnected, true);
      expect(wa.isEmbeddedSignup, true);
      expect(wa.qualityRating, 'GREEN');
      expect(wa.templateStatus, 'APPROVED');
      expect(wa.tokenPreview, 'EAAG••••••••4321');

      final cfg = MetaEmbeddedSignupConfig.fromJson({
        'enabled': 1,
        'app_id': '2373309000097759',
        'config_id': '3143524932663630',
        'graph_version': 'v21.0',
      });
      expect(cfg.enabled, true);
      expect(cfg.appId, '2373309000097759');
      expect(cfg.configId, '3143524932663630');
    });

    test('WhatsApp Meta endpoints and bridge URL builder match backend routes', () {
      expect(ApiConstants.settingsWhatsApp, '/settings/whatsapp');
      expect(ApiConstants.settingsWhatsAppMetaConfig, '/settings/whatsapp/meta-config');
      expect(ApiConstants.settingsWhatsAppMetaConnect, '/settings/whatsapp/meta-connect');
      expect(ApiConstants.settingsWhatsAppMetaSync, '/settings/whatsapp/meta-sync');
      expect(ApiConstants.settingsWhatsAppMetaTemplate, '/settings/whatsapp/meta-template');
      expect(ApiConstants.settingsWhatsAppMetaDisconnect, '/settings/whatsapp/meta-disconnect');
      expect(ApiConstants.settingsWhatsAppTest, '/settings/whatsapp/test');
      expect(
        ApiConstants.whatsappEmbeddedSignupBridgeUrl('https://www.doodhbee.com/api'),
        'https://www.doodhbee.com/whatsapp/embedded-signup-bridge',
      );
      expect(
        ApiConstants.whatsappEmbeddedSignupBridgeUrl('http://localhost/doodhbee/api/'),
        'http://localhost/doodhbee/whatsapp/embedded-signup-bridge',
      );
    });
  });

  group('Mobile Security Guard Tests', () {
    test('Embedded Signup WebView navigation allowlist and bridge origin checks', () {
      final bridgeUri =
          Uri.parse('https://www.doodhbee.com/whatsapp/embedded-signup-bridge');

      expect(
        WhatsAppEmbeddedSignupScreen.isAllowedNavigationUri(bridgeUri, bridgeUri),
        true,
      );
      expect(
        WhatsAppEmbeddedSignupScreen.isAllowedNavigationUri(
          Uri.parse('https://www.facebook.com/v21.0/dialog/oauth'),
          bridgeUri,
        ),
        true,
      );
      expect(
        WhatsAppEmbeddedSignupScreen.isAllowedNavigationUri(
          Uri.parse('https://web.facebook.com/login'),
          bridgeUri,
        ),
        true,
      );
      expect(
        WhatsAppEmbeddedSignupScreen.isAllowedNavigationUri(
          Uri.parse('https://evil.example.com/phish'),
          bridgeUri,
        ),
        false,
      );
      expect(
        WhatsAppEmbeddedSignupScreen.isAllowedNavigationUri(
          Uri.parse('https://facebook.com.evil.com/login'),
          bridgeUri,
        ),
        false,
      );
      expect(
        WhatsAppEmbeddedSignupScreen.isAllowedNavigationUri(
          Uri.parse('http://www.doodhbee.com/whatsapp/embedded-signup-bridge'),
          bridgeUri,
        ),
        false,
      );

      expect(
        WhatsAppEmbeddedSignupScreen.isTrustedBridgeUrl(bridgeUri, bridgeUri),
        true,
      );
      expect(
        WhatsAppEmbeddedSignupScreen.isTrustedBridgeUrl(
          Uri.parse('https://www.facebook.com/dialog/oauth'),
          bridgeUri,
        ),
        false,
      );
    });

    test('ApiClient enforces HTTPS base URLs in release mode', () {
      expect(
        ApiClient.isAllowedBaseUrl('https://www.doodhbee.com/api', isRelease: true),
        true,
      );
      expect(
        ApiClient.isAllowedBaseUrl('http://10.0.2.2/doodhbee/api', isRelease: true),
        false,
      );
      expect(
        ApiClient.isAllowedBaseUrl('http://10.0.2.2/doodhbee/api', isRelease: false),
        true,
      );
    });
  });
}
