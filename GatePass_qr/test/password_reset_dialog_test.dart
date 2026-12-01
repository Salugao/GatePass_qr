import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:gatepass_qr/api_client.dart';
import 'package:gatepass_qr/main.dart';

void main() {
  testWidgets('submits a confirmed password change and closes the dialog', (
    tester,
  ) async {
    String? submittedCurrentPassword;
    String? submittedNewPassword;

    await tester.pumpWidget(
      MaterialApp(
        home: Builder(
          builder: (context) => Scaffold(
            body: TextButton(
              onPressed: () => showDialog<bool>(
                context: context,
                builder: (context) => PasswordChangeDialog(
                  currentPasswordLabel: 'Current password',
                  onSubmit: (currentPassword, newPassword) async {
                    submittedCurrentPassword = currentPassword;
                    submittedNewPassword = newPassword;
                    return {'message': 'Password updated.'};
                  },
                ),
              ),
              child: const Text('Open password form'),
            ),
          ),
        ),
      ),
    );

    await tester.tap(find.text('Open password form'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextField).at(0), 'CurrentPass!123');
    await tester.enterText(find.byType(TextField).at(1), 'UpdatedPass!123');
    await tester.enterText(find.byType(TextField).at(2), 'UpdatedPass!123');
    await tester.tap(find.text('Save password'));
    await tester.pumpAndSettle();

    expect(submittedCurrentPassword, 'CurrentPass!123');
    expect(submittedNewPassword, 'UpdatedPass!123');
    expect(find.text('Change password'), findsNothing);
    expect(tester.takeException(), isNull);
  });

  testWidgets('submits a password reset request and closes the dialog', (
    tester,
  ) async {
    String? submittedEmail;
    var resetRequested = false;

    await tester.pumpWidget(
      MaterialApp(
        home: Builder(
          builder: (context) => Scaffold(
            body: TextButton(
              onPressed: () async {
                final requested = await showDialog<bool>(
                  context: context,
                  builder: (context) => PasswordResetDialog(
                    initialEmail: 'member@campus.test',
                    onSubmit: (email) async {
                      submittedEmail = email;
                      return {'message': 'sent'};
                    },
                  ),
                );
                resetRequested = requested == true;
              },
              child: const Text('Open reset form'),
            ),
          ),
        ),
      ),
    );

    await tester.tap(find.text('Open reset form'));
    await tester.pumpAndSettle();
    expect(find.text('member@campus.test'), findsOneWidget);

    await tester.tap(find.text('Send reset link'));
    await tester.pumpAndSettle();

    expect(submittedEmail, 'member@campus.test');
    expect(resetRequested, isTrue);
    expect(find.text('Reset your password'), findsNothing);
  });

  testWidgets('keeps the form open and shows a recoverable API error', (
    tester,
  ) async {
    await tester.pumpWidget(
      MaterialApp(
        home: Builder(
          builder: (context) => Scaffold(
            body: TextButton(
              onPressed: () => showDialog<bool>(
                context: context,
                builder: (context) => PasswordResetDialog(
                  initialEmail: 'member@campus.test',
                  onSubmit: (_) async => throw const ApiException(
                    'Please wait before requesting another reset link.',
                    429,
                  ),
                ),
              ),
              child: const Text('Open reset form'),
            ),
          ),
        ),
      ),
    );

    await tester.tap(find.text('Open reset form'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Send reset link'));
    await tester.pumpAndSettle();

    expect(find.text('Reset your password'), findsOneWidget);
    expect(
      find.text('Please wait before requesting another reset link.'),
      findsOneWidget,
    );
    expect(tester.takeException(), isNull);
  });
}
