import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:gatepass_qr/api_client.dart';
import 'package:gatepass_qr/main.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  setUp(() {
    FlutterSecureStorage.setMockInitialValues({});
  });

  testWidgets('sends administrator report filters to the Laravel report API', (
    tester,
  ) async {
    var reportRequests = 0;
    final client = MobileApiClient(
      client: MockClient((request) async {
        if (request.url.path == '/api/mobile/login') {
          return http.Response(
            jsonEncode({'access_token': 'admin-session'}),
            201,
          );
        }
        expect(request.url.path, '/api/mobile/reports');
        expect(request.headers['authorization'], 'Bearer admin-session');
        reportRequests++;
        if (reportRequests > 1) {
          expect(request.url.queryParameters['visitor'], 'Journey Visitor');
          expect(request.url.queryParameters['office_id'], '7');
          expect(request.url.queryParameters['status'], 'completed');
          expect(request.url.queryParameters['security_personnel_id'], '12');
          expect(request.url.queryParameters['office_personnel_id'], '13');
        }
        return http.Response(
          jsonEncode({
            'report_types': [
              'occupancy',
              'visitor_summary',
              'gate_report',
              'office_report',
              'visitor_journey',
              'incident_log',
            ],
            'filter_options': {
              'offices': [
                {'id': 7, 'name': 'Alumni Office'},
              ],
              'security_personnel': [
                {'id': 12, 'name': 'Gate Guard'},
              ],
              'office_personnel': [
                {'id': 13, 'name': 'Office Handler'},
              ],
              'statuses': ['completed'],
            },
            'data': {
              'headers': ['Visit date', 'Visitor'],
              'rows': [],
              'total': 0,
            },
          }),
          200,
        );
      }),
    );
    await client.login({'login': 'admin@campus.test', 'password': 'secret'});

    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: MobileReportsView(role: 'administrator', apiClient: client),
        ),
      ),
    );
    await tester.pumpAndSettle();

    await tester.enterText(
      find.byWidgetPredicate(
        (widget) =>
            widget is TextField &&
            widget.decoration?.labelText == 'Visitor name or ID',
      ),
      'Journey Visitor',
    );
    await tester.tap(find.byType(DropdownButtonFormField<int>).at(0));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Alumni Office').last);
    await tester.pumpAndSettle();
    await tester.tap(find.text('All statuses'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('completed').last);
    await tester.pumpAndSettle();
    await tester.tap(find.byType(DropdownButtonFormField<int>).at(1));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Gate Guard').last);
    await tester.pumpAndSettle();
    await tester.tap(find.byType(DropdownButtonFormField<int>).at(2));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Office Handler').last);
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.text('Load report'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Load report'));
    await tester.pumpAndSettle();

    expect(reportRequests, 2);
    expect(find.text('Matching records'), findsOneWidget);
  });
}
