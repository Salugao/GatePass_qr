import 'dart:convert';
import 'dart:math';

import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:http/http.dart' as http;

class ApiException implements Exception {
  const ApiException(this.message, this.statusCode);

  final String message;
  final int statusCode;

  @override
  String toString() => message;
}

class MobileApiClient {
  MobileApiClient({http.Client? client}) : _client = client ?? http.Client();

  static const String _defaultBaseUrl = 'http://10.0.2.2:8000/api';
  static const String _tokenStorageKey = 'gatepass_mobile_token';
  static const String _deviceStorageKey = 'gatepass_device_id';
  static const String _visitorRequestStorageKey =
      'gatepass_visitor_request_reference';
  static const String _visitorRequestHistoryStorageKey =
      'gatepass_visitor_request_references';
  static final FlutterSecureStorage _storage = FlutterSecureStorage();

  final http.Client _client;
  VoidCallback? onUnauthorized;

  Uri get _baseUri {
    final configured = const String.fromEnvironment(
      'GATEPASS_API_URL',
      defaultValue: _defaultBaseUrl,
    );
    return Uri.parse(configured.endsWith('/') ? configured : '$configured/');
  }

  Future<String?> readToken() => _storage.read(key: _tokenStorageKey);

  Future<void> clearToken() => _storage.delete(key: _tokenStorageKey);

  Future<String?> readVisitorRequestReference() async {
    final references = await readVisitorRequestReferences();
    return references.isEmpty ? null : references.first;
  }

  Future<List<String>> readVisitorRequestReferences() async {
    final encoded = await _storage.read(key: _visitorRequestHistoryStorageKey);
    if (encoded != null) {
      try {
        final decoded = jsonDecode(encoded);
        if (decoded is List) {
          return decoded
              .whereType<String>()
              .where((reference) => reference.isNotEmpty)
              .toSet()
              .toList();
        }
      } on FormatException {
        await _storage.delete(key: _visitorRequestHistoryStorageKey);
      }
    }

    final legacyReference = await _storage.read(key: _visitorRequestStorageKey);
    if (legacyReference == null || legacyReference.isEmpty) return [];

    await _writeVisitorRequestReferences([legacyReference]);
    return [legacyReference];
  }

  Future<void> saveVisitorRequestReference(String reference) async {
    final references = await readVisitorRequestReferences();
    await _writeVisitorRequestReferences([
      reference,
      ...references.where((savedReference) => savedReference != reference),
    ]);
  }

  Future<void> removeVisitorRequestReference(String reference) async {
    final references = await readVisitorRequestReferences();
    await _writeVisitorRequestReferences(
      references
          .where((savedReference) => savedReference != reference)
          .toList(),
    );
  }

  Future<void> clearVisitorRequestReference() async {
    await _storage.delete(key: _visitorRequestStorageKey);
    await _storage.delete(key: _visitorRequestHistoryStorageKey);
  }

  Future<void> _writeVisitorRequestReferences(List<String> references) async {
    await _storage.write(
      key: _visitorRequestHistoryStorageKey,
      value: jsonEncode(references),
    );
    if (references.isEmpty) {
      await _storage.delete(key: _visitorRequestStorageKey);
    } else {
      await _storage.write(
        key: _visitorRequestStorageKey,
        value: references.first,
      );
    }
  }

  Future<Map<String, dynamic>> getPublic(String path) =>
      _send(path, authenticated: false);

  Future<Map<String, dynamic>> postPublic(
    String path,
    Map<String, dynamic> body,
  ) => _send(path, method: 'POST', body: body, authenticated: false);

  Future<String> deviceId() async {
    final existing = await _storage.read(key: _deviceStorageKey);
    if (existing != null) {
      return existing;
    }
    final created = _uuidV4();
    await _storage.write(key: _deviceStorageKey, value: created);
    return created;
  }

  String newScanId() => _uuidV4();

  String _pendingScanStorageKey(int userId) => 'gatepass_pending_scan_$userId';

  Future<void> savePendingScan(
    int userId,
    String path,
    Map<String, dynamic> payload,
  ) async {
    await _storage.write(
      key: _pendingScanStorageKey(userId),
      value: jsonEncode({'path': path, 'payload': payload}),
    );
  }

  Future<Map<String, dynamic>?> readPendingScan(int userId) async {
    final encoded = await _storage.read(key: _pendingScanStorageKey(userId));
    if (encoded == null) {
      return null;
    }
    try {
      final decoded = jsonDecode(encoded);
      return decoded is Map<String, dynamic> ? decoded : null;
    } on FormatException {
      await clearPendingScan(userId);
      return null;
    }
  }

  Future<void> clearPendingScan(int userId) =>
      _storage.delete(key: _pendingScanStorageKey(userId));

  Future<Map<String, dynamic>> login(Map<String, dynamic> credentials) async {
    final response = await _send(
      'mobile/login',
      method: 'POST',
      body: credentials,
      authenticated: false,
    );
    final token = response['access_token'];
    if (token is! String || token.isEmpty) {
      throw const ApiException(
        'The server did not return a valid session token.',
        500,
      );
    }
    await _storage.write(key: _tokenStorageKey, value: token);
    return response;
  }

  Future<Map<String, dynamic>> requestPasswordReset(String email) => _send(
    'mobile/password/forgot',
    method: 'POST',
    body: {'email': email},
    authenticated: false,
  );

  Future<Map<String, dynamic>> get(String path) => _send(path);

  Future<Map<String, dynamic>> post(
    String path, [
    Map<String, dynamic>? body,
  ]) => _send(path, method: 'POST', body: body);

  Future<Map<String, dynamic>> put(String path, Map<String, dynamic> body) =>
      _send(path, method: 'PUT', body: body);

  Future<Map<String, dynamic>> _send(
    String path, {
    String method = 'GET',
    Map<String, dynamic>? body,
    bool authenticated = true,
  }) async {
    final token = authenticated ? await readToken() : null;
    final headers = <String, String>{
      'Accept': 'application/json',
      'Content-Type': 'application/json',
    };
    if (token != null) {
      headers['Authorization'] = 'Bearer $token';
    }

    final uri = _baseUri.resolve(path);
    late final http.Response response;
    try {
      switch (method) {
        case 'POST':
          response = await _client
              .post(uri, headers: headers, body: jsonEncode(body ?? {}))
              .timeout(const Duration(seconds: 20));
        case 'PUT':
          response = await _client
              .put(uri, headers: headers, body: jsonEncode(body ?? {}))
              .timeout(const Duration(seconds: 20));
        default:
          response = await _client
              .get(uri, headers: headers)
              .timeout(const Duration(seconds: 20));
      }
    } on Exception {
      throw const ApiException(
        'Could not reach GatePassQR. Check the connection and try again.',
        0,
      );
    }

    final decoded = _decode(response.body);
    if (response.statusCode < 200 || response.statusCode >= 300) {
      if (response.statusCode == 401 && authenticated) {
        await clearToken();
        onUnauthorized?.call();
      }
      throw ApiException(
        _message(decoded, response.statusCode),
        response.statusCode,
      );
    }
    return decoded;
  }

  Map<String, dynamic> _decode(String source) {
    if (source.isEmpty) {
      return <String, dynamic>{};
    }
    try {
      final decoded = jsonDecode(source);
      return decoded is Map<String, dynamic> ? decoded : <String, dynamic>{};
    } on FormatException {
      return <String, dynamic>{};
    }
  }

  String _message(Map<String, dynamic> data, int statusCode) {
    final directMessage = data['message'];
    if (directMessage is String && directMessage.isNotEmpty) {
      return directMessage;
    }
    final errors = data['errors'];
    if (errors is Map<String, dynamic>) {
      for (final value in errors.values) {
        if (value is List && value.isNotEmpty && value.first is String) {
          return value.first as String;
        }
      }
    }
    return 'GatePassQR returned an unexpected response ($statusCode).';
  }

  String _uuidV4() {
    final random = Random.secure();
    final bytes = List<int>.generate(16, (_) => random.nextInt(256));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    final hex = bytes
        .map((value) => value.toRadixString(16).padLeft(2, '0'))
        .join();
    return '${hex.substring(0, 8)}-${hex.substring(8, 12)}-${hex.substring(12, 16)}-'
        '${hex.substring(16, 20)}-${hex.substring(20)}';
  }
}
