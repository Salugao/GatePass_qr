import 'dart:convert';

import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:gatepass_qr/api_client.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  setUp(() {
    FlutterSecureStorage.setMockInitialValues({});
  });

  test(
    'stores the API session securely and sends it on authenticated requests',
    () async {
      final client = MobileApiClient(
        client: MockClient((request) async {
          if (request.url.path == '/api/mobile/login') {
            return http.Response(
              jsonEncode({
                'access_token': 'session-secret',
                'data': {'id': 12},
              }),
              201,
            );
          }

          expect(request.headers['authorization'], 'Bearer session-secret');
          return http.Response(
            jsonEncode({
              'data': {'id': 12},
            }),
            200,
          );
        }),
      );

      final login = await client.login({
        'login': 'student@campus.test',
        'password': 'password',
      });
      final account = await client.get('mobile/user');

      expect(login['data'], {'id': 12});
      expect(account['data'], {'id': 12});
      expect(await client.readToken(), 'session-secret');
      expect(await client.deviceId(), matches(RegExp(r'^[0-9a-f-]{36}$')));
      expect(await client.deviceId(), await client.deviceId());
    },
  );

  test('requests a password reset without an authenticated session', () async {
    final client = MobileApiClient(
      client: MockClient((request) async {
        expect(request.method, 'POST');
        expect(request.url.path, '/api/mobile/password/forgot');
        expect(request.headers.containsKey('authorization'), isFalse);
        expect(jsonDecode(request.body), {'email': 'member@campus.test'});

        return http.Response(
          jsonEncode({'message': 'If the account exists, check your email.'}),
          200,
        );
      }),
    );

    final result = await client.requestPasswordReset('member@campus.test');

    expect(result['message'], 'If the account exists, check your email.');
  });

  test(
    'preserves and retrieves multiple visitor tracking references',
    () async {
      final client = MobileApiClient(
        client: MockClient((_) async => http.Response('', 200)),
      );

      await client.saveVisitorRequestReference('first-reference');
      await client.saveVisitorRequestReference('second-reference');

      expect(await client.readVisitorRequestReferences(), [
        'second-reference',
        'first-reference',
      ]);
      expect(await client.readVisitorRequestReference(), 'second-reference');

      await client.removeVisitorRequestReference('second-reference');
      expect(await client.readVisitorRequestReferences(), ['first-reference']);
    },
  );

  test(
    'sends visitor requests without staff authentication and stores tracking references',
    () async {
      final client = MobileApiClient(
        client: MockClient((request) async {
          if (request.url.path == '/api/mobile/login') {
            return http.Response(
              jsonEncode({'access_token': 'staff-session'}),
              201,
            );
          }

          expect(request.headers.containsKey('authorization'), isFalse);
          if (request.method == 'GET') {
            expect(request.url.path, '/api/mobile/visitor/offices');
            return http.Response(jsonEncode({'data': []}), 200);
          }

          expect(request.url.path, '/api/mobile/visitor-requests');
          expect(jsonDecode(request.body), {'name': 'Mobile Visitor'});
          return http.Response(
            jsonEncode({
              'data': {'tracking_code': 'visitor-reference'},
            }),
            201,
          );
        }),
      );
      await client.login({'login': 'staff@campus.test', 'password': 'secret'});

      await client.getPublic('mobile/visitor/offices');
      final response = await client.postPublic('mobile/visitor-requests', {
        'name': 'Mobile Visitor',
      });
      await client.saveVisitorRequestReference(
        response['data']['tracking_code'] as String,
      );

      expect(await client.readVisitorRequestReference(), 'visitor-reference');
      await client.clearVisitorRequestReference();
      expect(await client.readVisitorRequestReference(), isNull);
    },
  );

  test(
    'clears an invalidated session after an authenticated 401 response',
    () async {
      var sessionExpired = false;
      final client = MobileApiClient(
        client: MockClient((request) async {
          if (request.url.path == '/api/mobile/login') {
            return http.Response(
              jsonEncode({'access_token': 'revoked-session'}),
              201,
            );
          }

          expect(request.headers['authorization'], 'Bearer revoked-session');
          return http.Response(
            jsonEncode({'message': 'Unauthenticated.'}),
            401,
          );
        }),
      );
      client.onUnauthorized = () {
        sessionExpired = true;
      };

      await client.login({
        'login': 'member@campus.test',
        'password': 'password',
      });
      await expectLater(
        client.get('mobile/user'),
        throwsA(isA<ApiException>()),
      );

      expect(await client.readToken(), isNull);
      expect(sessionExpired, isTrue);
    },
  );

  test(
    'keeps pending scans isolated by operator and clears them after retry',
    () async {
      final client = MobileApiClient(
        client: MockClient((_) async => http.Response('', 500)),
      );
      const operatorId = 41;
      const scanPath = 'mobile/laboratory/scan';
      final payload = {
        'token': 'short-lived-qr-token',
        'deviceId': 'device-41',
        'scanId': 'scan-41',
      };

      await client.savePendingScan(operatorId, scanPath, payload);

      expect(await client.readPendingScan(operatorId), {
        'path': scanPath,
        'payload': payload,
      });
      expect(await client.readPendingScan(operatorId + 1), isNull);

      await client.clearPendingScan(operatorId);

      expect(await client.readPendingScan(operatorId), isNull);
    },
  );
}
