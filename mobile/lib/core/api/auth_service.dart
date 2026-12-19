import 'dart:convert';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:shared_preferences/shared_preferences.dart';
import '../constants/api_constants.dart';
import '../database/database_helper.dart';
import 'api_client.dart';

class AuthService {
  final ApiClient _api = ApiClient();
  final FlutterSecureStorage _storage = const FlutterSecureStorage();

  static const String _keyToken = 'auth_token';
  static const String _keyUser = 'auth_user';

  Future<ApiResponse> login(String login, String password) async {
    final res = await _api.post(ApiConstants.login, data: {
      'login': login,
      'password': password,
      'device_name': 'DoodhBee Mobile App',
    });

    if (res.success && res.data != null) {
      final token = res.data['token'];
      final user = res.data['user'] ?? res.data['tenant'];
      final prefs = await SharedPreferences.getInstance();

      // Clear cached offline SQLite data if switching to a different tenant/user
      if (user is Map) {
        final prevRaw = prefs.getString(_keyUser);
        if (prevRaw != null && prevRaw.isNotEmpty) {
          try {
            final prev = jsonDecode(prevRaw);
            if (prev is Map &&
                (prev['id']?.toString() != user['id']?.toString() ||
                    prev['user_id']?.toString() != user['user_id']?.toString())) {
              await DatabaseHelper().clearAllData();
            }
          } catch (_) {}
        }
      }

      if (token != null) {
        await _storage.write(key: _keyToken, value: token);
      }
      if (user != null) {
        await prefs.setString(_keyUser, jsonEncode(user));
      }
    }
    return res;
  }

  Future<ApiResponse> forgotPassword(String email) async {
    return await _api.post(ApiConstants.forgotPassword, data: {
      'email': email.trim(),
    });
  }

  Future<ApiResponse> resetPassword({
    required String email,
    required String code,
    required String newPassword,
    required String confirmPassword,
  }) async {
    return await _api.post(ApiConstants.resetPassword, data: {
      'email': email.trim(),
      'code': code.trim(),
      'new_password': newPassword,
      'confirm_password': confirmPassword,
    });
  }

  Future<ApiResponse> changePassword({
    required String currentPassword,
    required String newPassword,
    required String confirmPassword,
  }) async {
    return await _api.post(ApiConstants.changePassword, data: {
      'current_password': currentPassword,
      'new_password': newPassword,
      'confirm_password': confirmPassword,
    });
  }

  Future<void> logout() async {
    try {
      await _api.post(ApiConstants.logout);
    } catch (_) {}
    try {
      await DatabaseHelper().clearAllData();
    } catch (_) {}
    await _storage.delete(key: _keyToken);
    final prefs = await SharedPreferences.getInstance();
    await prefs.remove(_keyUser);
  }

  Future<bool> isLoggedIn() async {
    final token = await _storage.read(key: _keyToken);
    return token != null && token.isNotEmpty;
  }

  Future<String?> getToken() async {
    return await _storage.read(key: _keyToken);
  }

  Future<Map<String, dynamic>?> getSavedUser() async {
    final prefs = await SharedPreferences.getInstance();
    final str = prefs.getString(_keyUser);
    if (str != null && str.isNotEmpty) {
      return jsonDecode(str);
    }
    return null;
  }
}
