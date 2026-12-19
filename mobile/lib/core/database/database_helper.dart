import 'dart:convert';
import 'package:sqflite/sqflite.dart';
import 'package:path/path.dart';
import '../utils/json_parsers.dart';

class DatabaseHelper {
  static final DatabaseHelper _instance = DatabaseHelper._internal();
  factory DatabaseHelper() => _instance;
  DatabaseHelper._internal();

  static Database? _database;

  Future<Database> get database async {
    if (_database != null) return _database!;
    _database = await _initDatabase();
    return _database!;
  }

  Future<Database> _initDatabase() async {
    final dbPath = await getDatabasesPath();
    final path = join(dbPath, 'doodhbee_offline.db');

    return await openDatabase(
      path,
      version: 1,
      onCreate: _createTables,
    );
  }

  Future<void> _createTables(Database db, int version) async {
    // 1. Deliveries Run-Sheet Table
    await db.execute('''
      CREATE TABLE deliveries (
        local_id INTEGER PRIMARY KEY AUTOINCREMENT,
        server_id INTEGER,
        customer_id INTEGER NOT NULL,
        customer_name TEXT NOT NULL,
        customer_phone TEXT,
        address TEXT,
        route_name TEXT,
        product_id INTEGER,
        product_name TEXT,
        unit TEXT DEFAULT 'L',
        delivery_date TEXT NOT NULL,
        shift TEXT NOT NULL,
        quantity REAL NOT NULL,
        status TEXT NOT NULL,
        notes TEXT,
        is_on_leave INTEGER DEFAULT 0,
        synced INTEGER DEFAULT 1
      )
    ''');

    // 2. Customers Table
    await db.execute('''
      CREATE TABLE customers (
        id INTEGER PRIMARY KEY,
        route_id INTEGER,
        name TEXT NOT NULL,
        phone TEXT NOT NULL,
        address TEXT,
        route_name TEXT,
        milk_types TEXT,
        status TEXT DEFAULT 'active'
      )
    ''');

    // 3. Offline Outbox Queue (FIFO mutations to sync to server)
    await db.execute('''
      CREATE TABLE sync_outbox (
        id TEXT PRIMARY KEY,
        endpoint TEXT NOT NULL,
        method TEXT NOT NULL,
        payload_json TEXT NOT NULL,
        created_at TEXT NOT NULL,
        retry_count INTEGER DEFAULT 0,
        status TEXT DEFAULT 'pending'
      )
    ''');
  }

  // Helper Methods for Deliveries
  Future<void> markDeliverySynced({
    required int customerId,
    required String date,
    required String shift,
  }) async {
    final db = await database;
    await db.update(
      'deliveries',
      {'synced': 1},
      where: 'customer_id = ? AND delivery_date = ? AND shift = ?',
      whereArgs: [customerId, date, shift],
    );
  }

  Future<void> upsertDeliveries(List<Map<String, dynamic>> items, String date, String shift, {String? route}) async {
    final db = await database;

    // Check which customers have pending unflushed outbox entries for this date/shift
    final pendingOutbox = await getPendingOutbox();
    final pendingCustomerIds = <int>{};
    for (var t in pendingOutbox) {
      try {
        final p = jsonDecode(t['payload_json'] as String);
        final cId = p['customer_id'] as int?;
        final dDate = (p['delivery_date'] ?? p['date']) as String?;
        final dShift = p['shift'] as String?;
        if (cId != null && dDate == date && dShift == shift) {
          pendingCustomerIds.add(cId);
        }
      } catch (_) {}
    }

    final batch = db.batch();
    final serverCustomerIds = <int>{};

    for (var it in items) {
      final customerId = parseInt(it['customer_id']);
      if (customerId <= 0) continue;
      serverCustomerIds.add(customerId);

      // If customer has a pending outbox modification that hasn't synced to server yet, keep the local optimistic state
      if (pendingCustomerIds.contains(customerId)) {
        continue;
      }

      // Delete any existing local records for this customer on this date/shift to prevent duplicates
      batch.delete(
        'deliveries',
        where: 'customer_id = ? AND delivery_date = ? AND shift = ?',
        whereArgs: [customerId, date, shift],
      );

      // Insert the authoritative server record (synced = 1)
      batch.insert('deliveries', {
        'server_id': parseNullableInt(it['id']),
        'customer_id': customerId,
        'customer_name': it['customer_name']?.toString() ?? 'Customer',
        'customer_phone': it['customer_phone']?.toString() ?? '',
        'address': it['address']?.toString() ?? '',
        'route_name': it['route_name']?.toString() ?? 'Main Route',
        'product_id': parseInt(it['product_id'], 1),
        'product_name': it['product_name']?.toString() ?? 'Fresh Milk',
        'unit': it['unit']?.toString() ?? 'L',
        'delivery_date': date,
        'shift': shift,
        'quantity': parseDouble(it['quantity'], 1.0),
        'status': it['status']?.toString() ?? 'pending',
        'notes': it['notes']?.toString() ?? '',
        'is_on_leave': (parseBool(it['is_on_leave']) || it['status'] == 'leave') ? 1 : 0,
        'synced': 1,
      });
    }

    // Prune stale synced rows for this date/shift (and route) no longer scheduled for this shift
    final keepIds = <int>{...serverCustomerIds, ...pendingCustomerIds};
    String pruneWhere = 'delivery_date = ? AND shift = ? AND synced = 1';
    final pruneArgs = <dynamic>[date, shift];
    if (route != null && route.isNotEmpty) {
      pruneWhere += ' AND route_name = ?';
      pruneArgs.add(route);
    }
    if (keepIds.isNotEmpty) {
      final placeholders = List.filled(keepIds.length, '?').join(', ');
      pruneWhere += ' AND customer_id NOT IN ($placeholders)';
      pruneArgs.addAll(keepIds);
    }
    batch.delete('deliveries', where: pruneWhere, whereArgs: pruneArgs);

    await batch.commit(noResult: true);
  }

  Future<List<Map<String, dynamic>>> getLocalDeliveries(String date, String shift, {String? route, String? search}) async {
    final db = await database;
    String where = 'delivery_date = ? AND shift = ?';
    List<dynamic> whereArgs = [date, shift];

    if (route != null && route.isNotEmpty) {
      where += ' AND route_name = ?';
      whereArgs.add(route);
    }

    if (search != null && search.trim().isNotEmpty) {
      final term = '%${search.trim()}%';
      where += ' AND (customer_name LIKE ? OR customer_phone LIKE ? OR address LIKE ?)';
      whereArgs.addAll([term, term, term]);
    }

    return await db.query(
      'deliveries',
      where: where,
      whereArgs: whereArgs,
      orderBy: 'route_name ASC, customer_name ASC',
    );
  }

  Future<void> updateDeliveryLocally({
    required int customerId,
    required String date,
    required String shift,
    required String status,
    required double quantity,
    String? notes,
  }) async {
    final db = await database;
    await db.update(
      'deliveries',
      {
        'status': status,
        'quantity': quantity,
        'notes': notes ?? '',
        'synced': 0, // Mark as dirty/pending offline sync
      },
      where: 'customer_id = ? AND delivery_date = ? AND shift = ?',
      whereArgs: [customerId, date, shift],
    );
  }

  // Outbox Queue Methods
  Future<void> enqueueOutbox({
    required String id,
    required String endpoint,
    required String method,
    required String payloadJson,
  }) async {
    final db = await database;
    await db.insert('sync_outbox', {
      'id': id,
      'endpoint': endpoint,
      'method': method,
      'payload_json': payloadJson,
      'created_at': DateTime.now().toIso8601String(),
      'retry_count': 0,
      'status': 'pending',
    });
  }

  Future<List<Map<String, dynamic>>> getPendingOutbox() async {
    final db = await database;
    return await db.query(
      'sync_outbox',
      where: "status = 'pending'",
      orderBy: 'created_at ASC',
    );
  }

  Future<void> removeOutbox(String id) async {
    final db = await database;
    await db.delete('sync_outbox', where: 'id = ?', whereArgs: [id]);
  }

  Future<int> getPendingOutboxCount() async {
    final db = await database;
    final res = await db.rawQuery("SELECT COUNT(*) as count FROM sync_outbox WHERE status = 'pending'");
    return Sqflite.firstIntValue(res) ?? 0;
  }

  /// Remove cached records for a deleted customer.
  Future<void> deleteCustomerLocally(int customerId) async {
    final db = await database;
    await db.transaction((txn) async {
      await txn.delete('deliveries', where: 'customer_id = ?', whereArgs: [customerId]);
      await txn.delete('customers', where: 'id = ?', whereArgs: [customerId]);
    });
  }

  /// Clear all tenant-scoped offline data (deliveries, customers, sync_outbox) on logout or account switch.
  Future<void> clearAllData() async {
    final db = await database;
    await db.transaction((txn) async {
      await txn.delete('deliveries');
      await txn.delete('customers');
      await txn.delete('sync_outbox');
    });
  }
}
