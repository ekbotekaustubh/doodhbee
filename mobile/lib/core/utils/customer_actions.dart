import 'package:flutter/material.dart';
import '../api/api_client.dart';
import '../constants/api_constants.dart';
import '../database/database_helper.dart';
import '../../models/customer.dart';

/// Prompts for confirmation and deletes [customer] via the REST API,
/// clearing local offline cache rows and showing feedback on [context].
/// Returns `true` if the customer was deleted.
Future<bool> confirmAndDeleteCustomer({
  required BuildContext context,
  required ApiClient api,
  required Customer customer,
}) async {
  final confirmed = await showDialog<bool>(
    context: context,
    builder: (ctx) => AlertDialog(
      title: const Text('🗑️ Delete Customer'),
      content: Text(
        'Permanently delete ${customer.name}?\n\n'
        'This will remove all their subscriptions, deliveries, invoices, and payment history. '
        'To keep billing records, set their status to Inactive instead.',
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(ctx, false),
          child: const Text('Cancel'),
        ),
        ElevatedButton(
          onPressed: () => Navigator.pop(ctx, true),
          style: ElevatedButton.styleFrom(
            backgroundColor: const Color(0xFFDC2626),
            foregroundColor: Colors.white,
          ),
          child: const Text('Delete'),
        ),
      ],
    ),
  );

  if (confirmed != true || !context.mounted) return false;

  final res = await api.delete('${ApiConstants.customers}/${customer.id}');
  if (!context.mounted) return false;

  if (res.success) {
    await DatabaseHelper().deleteCustomerLocally(customer.id);
    if (!context.mounted) return true;
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(content: Text(res.message ?? 'Customer "${customer.name}" deleted.')),
    );
    return true;
  }

  ScaffoldMessenger.of(context).showSnackBar(
    SnackBar(
      content: Text(res.error ?? 'Failed to delete customer.'),
      backgroundColor: const Color(0xFFDC2626),
    ),
  );
  return false;
}
