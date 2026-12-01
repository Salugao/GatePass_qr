import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:gatepass_qr/api_client.dart';
import 'package:gatepass_qr/main.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:qr_flutter/qr_flutter.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  setUp(() {
    FlutterSecureStorage.setMockInitialValues({});
  });

  testWidgets('submits a visitor request and opens its tracking status', (
    tester,
  ) async {
    var statusChecks = 0;
    final client = MobileApiClient(
      client: MockClient((request) async {
        if (request.url.path == '/api/mobile/visitor/offices') {
          return http.Response(
            jsonEncode({
              'data': [
                {'id': 4, 'name': 'Guidance Office', 'status': 'active'},
              ],
            }),
            200,
          );
        }
        if (request.method == 'POST') {
          expect(request.url.path, '/api/mobile/visitor-requests');
          expect(jsonDecode(request.body), {
            'name': 'Mobile Visitor',
            'contact_number': '09170001111',
            'id_type': 'government',
            'id_number': 'GOV-12345',
            'purpose': 'Transcript request',
            'destination_office_id': 4,
            'visit_date': DateTime.now().toIso8601String().substring(0, 10),
            'party_size': 1,
          });
          return http.Response(
            jsonEncode({
              'data': {
                'tracking_code': 'f67c630d-61d2-47fa-9aa7-521dc75ab94d',
                'office_warning': false,
              },
            }),
            201,
          );
        }
        expect(
          request.url.path,
          '/api/mobile/visitor-requests/f67c630d-61d2-47fa-9aa7-521dc75ab94d',
        );
        statusChecks++;
        return http.Response(
          jsonEncode({
            'data': {
              'tracking_code': 'f67c630d-61d2-47fa-9aa7-521dc75ab94d',
              'name': 'Mobile Visitor',
              'purpose': 'Transcript request',
              'destination': 'Guidance Office',
              'visit_date': DateTime.now().toIso8601String().substring(0, 10),
              'status': statusChecks == 1 ? 'pending' : 'approved',
              'qr': statusChecks == 1
                  ? null
                  : {
                      'token': 'short-lived-pass-token',
                      'expires_at': DateTime.now()
                          .add(const Duration(seconds: 30))
                          .toIso8601String(),
                    },
            },
          }),
          200,
        );
      }),
    );

    await tester.pumpWidget(
      MaterialApp(home: VisitorRequestScreen(apiClient: client)),
    );
    await tester.pumpAndSettle();

    await tester.enterText(find.byType(TextFormField).at(0), 'Mobile Visitor');
    await tester.enterText(find.byType(TextFormField).at(1), '09170001111');
    await tester.tap(find.byType(DropdownButtonFormField<String>));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Government ID').last);
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextFormField).at(2), 'GOV-12345');
    await tester.enterText(
      find.byType(TextFormField).at(3),
      'Transcript request',
    );
    await tester.ensureVisible(find.text('Submit for review'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Submit for review'));
    await tester.pumpAndSettle();

    expect(find.text('Visitor request status'), findsOneWidget);
    expect(find.text('Status: pending'), findsOneWidget);
    expect(find.text('Office: Guidance Office'), findsOneWidget);
    expect(
      await client.readVisitorRequestReference(),
      'f67c630d-61d2-47fa-9aa7-521dc75ab94d',
    );

    await tester.tap(find.text('Refresh status'));
    await tester.pumpAndSettle();
    expect(find.text('Status: approved'), findsOneWidget);
    expect(find.byType(QrImageView), findsOneWidget);

    await tester.drag(find.byType(ListView), const Offset(0, -600));
    await tester.pumpAndSettle();
    await tester.tap(find.text('New visit request'));
    await tester.pumpAndSettle();
    expect(find.text('Saved visit requests'), findsOneWidget);
    expect(find.text('Request 1'), findsOneWidget);

    await tester.ensureVisible(find.text('Request 1'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Request 1'));
    await tester.pumpAndSettle();
    expect(find.text('Status: approved'), findsOneWidget);
    expect(find.byType(QrImageView), findsOneWidget);
  });
}
