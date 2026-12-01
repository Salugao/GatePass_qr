import 'dart:async';

import 'package:flutter/material.dart';
import 'package:mobile_scanner/mobile_scanner.dart';
import 'package:qr_flutter/qr_flutter.dart';

import 'api_client.dart';

void main() {
  WidgetsFlutterBinding.ensureInitialized();
  runApp(const GatePassApp());
}

final MobileApiClient mobileApi = MobileApiClient();

class GatePassApp extends StatefulWidget {
  const GatePassApp({super.key});

  @override
  State<GatePassApp> createState() => _GatePassAppState();
}

class _GatePassAppState extends State<GatePassApp> {
  bool _checkingSession = true;
  Map<String, dynamic>? _account;

  @override
  void initState() {
    super.initState();
    mobileApi.onUnauthorized = _handleUnauthorized;
    _restoreSession();
  }

  @override
  void dispose() {
    mobileApi.onUnauthorized = null;
    super.dispose();
  }

  void _handleUnauthorized() {
    if (!mounted) return;
    setState(() {
      _account = null;
      _checkingSession = false;
    });
  }

  Future<void> _restoreSession() async {
    final token = await mobileApi.readToken();
    Map<String, dynamic>? account;
    if (token != null) {
      try {
        account = _map((await mobileApi.get('mobile/user'))['data']);
      } on ApiException {
        account = null;
      }
    }
    if (!mounted) return;
    setState(() {
      _account = account;
      _checkingSession = false;
    });
  }

  void _signedIn(Map<String, dynamic> account) {
    setState(() => _account = account);
  }

  Future<void> _signedOut() async {
    try {
      await mobileApi.post('mobile/logout');
    } on ApiException {
      // The local session is cleared even if the server is unreachable.
    } finally {
      await mobileApi.clearToken();
      if (mounted) setState(() => _account = null);
    }
  }

  @override
  Widget build(BuildContext context) {
    return MaterialApp(
      title: 'GatePassQR',
      theme: ThemeData(
        colorScheme: ColorScheme.fromSeed(seedColor: const Color(0xff176b4d)),
        useMaterial3: true,
        inputDecorationTheme: const InputDecorationTheme(
          border: OutlineInputBorder(),
        ),
      ),
      home: _checkingSession
          ? const Scaffold(body: Center(child: CircularProgressIndicator()))
          : _account == null
          ? LoginScreen(onSignedIn: _signedIn)
          : HomeScreen(account: _account!, onSignOut: _signedOut),
    );
  }
}

class LoginScreen extends StatefulWidget {
  const LoginScreen({required this.onSignedIn, super.key});

  final ValueChanged<Map<String, dynamic>> onSignedIn;

  @override
  State<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends State<LoginScreen> {
  final _formKey = GlobalKey<FormState>();
  final _login = TextEditingController();
  final _password = TextEditingController();
  final _workspacePassword = TextEditingController();
  List<WorkspaceOption> _workspaces = [];
  WorkspaceOption? _workspace;
  bool _loading = false;
  bool _loadingWorkspaces = true;
  bool _obscurePassword = true;
  String? _error;

  @override
  void initState() {
    super.initState();
    _loadWorkspaces();
  }

  @override
  void dispose() {
    _login.dispose();
    _password.dispose();
    _workspacePassword.dispose();
    super.dispose();
  }

  Future<void> _loadWorkspaces() async {
    if (mounted) {
      setState(() {
        _loadingWorkspaces = true;
        _error = null;
      });
    }
    try {
      final response = await mobileApi.get('mobile/workspaces');
      final items = <WorkspaceOption>[];
      for (final value in _list(response['laboratories'])) {
        final item = _map(value);
        items.add(WorkspaceOption.fromMap(item, 'laboratory'));
      }
      for (final value in _list(response['offices'])) {
        final item = _map(value);
        items.add(WorkspaceOption.fromMap(item, 'office'));
      }
      if (mounted) setState(() => _workspaces = items);
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.message);
    } finally {
      if (mounted) setState(() => _loadingWorkspaces = false);
    }
  }

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate()) return;
    setState(() {
      _loading = true;
      _error = null;
    });
    final credentials = <String, dynamic>{};
    if (_workspace?.type == 'laboratory') {
      credentials['laboratory_id'] = _workspace!.id;
      credentials['password'] = _password.text;
    } else {
      credentials['login'] = _login.text.trim();
      credentials['password'] = _password.text;
      if (_workspace?.type == 'office') {
        credentials['office_id'] = _workspace!.id;
        credentials['office_password'] = _workspacePassword.text;
      }
    }

    try {
      final result = await mobileApi.login(credentials);
      final account = _map(result['data']);
      if (account['must_change_password'] == true) {
        await _showPasswordChange();
        return;
      }
      widget.onSignedIn(account);
    } on ApiException catch (error) {
      setState(() => _error = error.message);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _showForgotPassword() async {
    final email = _login.text.contains('@') ? _login.text.trim() : '';
    final requested = await showDialog<bool>(
      context: context,
      builder: (context) => PasswordResetDialog(
        initialEmail: email,
        onSubmit: mobileApi.requestPasswordReset,
      ),
    );

    if (requested == true && mounted) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text(
            'If the account exists, reset instructions have been sent.',
          ),
        ),
      );
    }
  }

  Future<void> _openVisitorRequest() async {
    final reference = await mobileApi.readVisitorRequestReference();
    if (!mounted) return;
    await Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (context) => VisitorRequestScreen(
          initialReference: reference,
          apiClient: mobileApi,
        ),
      ),
    );
  }

  Future<void> _showPasswordChange() async {
    final changed = await showDialog<bool>(
      context: context,
      barrierDismissible: false,
      builder: (context) => PasswordChangeDialog(
        currentPasswordLabel: 'Temporary password',
        onSubmit: (currentPassword, newPassword) =>
            mobileApi.put('mobile/password', {
              'current_password': currentPassword,
              'password': newPassword,
              'password_confirmation': newPassword,
            }),
      ),
    );
    if (changed == true) {
      await mobileApi.clearToken();
      if (mounted) {
        setState(
          () =>
              _error = 'Password changed. Sign in again with the new password.',
        );
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final needsPersonalLogin = _workspace?.type != 'laboratory';
    return Scaffold(
      body: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsets.all(24),
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 440),
              child: Form(
                key: _formKey,
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    const Icon(
                      Icons.qr_code_2,
                      size: 66,
                      color: Color(0xff176b4d),
                    ),
                    const SizedBox(height: 12),
                    Text(
                      'GatePassQR',
                      textAlign: TextAlign.center,
                      style: Theme.of(context).textTheme.headlineMedium,
                    ),
                    const SizedBox(height: 8),
                    const Text(
                      'Sign in with your existing campus account.',
                      textAlign: TextAlign.center,
                    ),
                    const SizedBox(height: 28),
                    if (_loadingWorkspaces)
                      const LinearProgressIndicator()
                    else
                      DropdownButtonFormField<WorkspaceOption?>(
                        initialValue: _workspace,
                        isExpanded: true,
                        decoration: const InputDecoration(
                          labelText: 'Scanner workspace (optional)',
                        ),
                        items: [
                          const DropdownMenuItem<WorkspaceOption?>(
                            value: null,
                            child: Text(
                              'Personal or security account',
                              maxLines: 1,
                              overflow: TextOverflow.ellipsis,
                            ),
                          ),
                          ..._workspaces.map(
                            (workspace) => DropdownMenuItem<WorkspaceOption?>(
                              value: workspace,
                              child: Text(
                                '${workspace.name} · ${workspace.type}',
                              ),
                            ),
                          ),
                        ],
                        onChanged: (value) =>
                            setState(() => _workspace = value),
                      ),
                    if (!_loadingWorkspaces && _workspaces.isEmpty)
                      Align(
                        alignment: Alignment.centerLeft,
                        child: TextButton.icon(
                          onPressed: _loadWorkspaces,
                          icon: const Icon(Icons.refresh),
                          label: const Text('Retry workspace list'),
                        ),
                      ),
                    if (needsPersonalLogin) ...[
                      const SizedBox(height: 14),
                      TextFormField(
                        controller: _login,
                        keyboardType: TextInputType.emailAddress,
                        autofillHints: const [AutofillHints.username],
                        decoration: const InputDecoration(
                          labelText: 'Username, email, or ID number',
                        ),
                        validator: (value) =>
                            needsPersonalLogin &&
                                (value == null || value.trim().isEmpty)
                            ? 'Enter your account name.'
                            : null,
                      ),
                    ],
                    const SizedBox(height: 14),
                    TextFormField(
                      controller: _password,
                      obscureText: _obscurePassword,
                      autofillHints: const [AutofillHints.password],
                      decoration: InputDecoration(
                        labelText: _workspace?.type == 'laboratory'
                            ? 'Laboratory password'
                            : 'Password',
                        suffixIcon: IconButton(
                          onPressed: () => setState(
                            () => _obscurePassword = !_obscurePassword,
                          ),
                          icon: Icon(
                            _obscurePassword
                                ? Icons.visibility
                                : Icons.visibility_off,
                          ),
                        ),
                      ),
                      validator: (value) => value == null || value.isEmpty
                          ? 'Enter your password.'
                          : null,
                    ),
                    if (_workspace?.type == 'office') ...[
                      const SizedBox(height: 14),
                      TextFormField(
                        controller: _workspacePassword,
                        obscureText: true,
                        decoration: const InputDecoration(
                          labelText: 'Office workspace password',
                        ),
                        validator: (value) =>
                            _workspace?.type == 'office' &&
                                (value == null || value.isEmpty)
                            ? 'Enter the office password.'
                            : null,
                      ),
                    ],
                    if (_error != null) ...[
                      const SizedBox(height: 14),
                      Text(
                        _error!,
                        style: TextStyle(
                          color: Theme.of(context).colorScheme.error,
                        ),
                      ),
                    ],
                    const SizedBox(height: 20),
                    FilledButton.icon(
                      onPressed: _loading ? null : _submit,
                      icon: _loading
                          ? const SizedBox.square(
                              dimension: 18,
                              child: CircularProgressIndicator(strokeWidth: 2),
                            )
                          : const Icon(Icons.login),
                      label: const Text('Sign in'),
                    ),
                    TextButton(
                      onPressed: _loading ? null : _showForgotPassword,
                      child: const Text('Forgot password?'),
                    ),
                    OutlinedButton.icon(
                      onPressed: _loading ? null : _openVisitorRequest,
                      icon: const Icon(Icons.event_available),
                      label: const Text('Request or track a visitor pass'),
                    ),
                    const SizedBox(height: 12),
                    const Text(
                      'Your account role is verified by GatePassQR after sign-in.',
                      textAlign: TextAlign.center,
                      style: TextStyle(fontSize: 12),
                    ),
                  ],
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}

class VisitorRequestScreen extends StatefulWidget {
  const VisitorRequestScreen({
    this.initialReference,
    this.apiClient,
    super.key,
  });

  final String? initialReference;
  final MobileApiClient? apiClient;

  @override
  State<VisitorRequestScreen> createState() => _VisitorRequestScreenState();
}

class _VisitorRequestScreenState extends State<VisitorRequestScreen> {
  late final MobileApiClient _api = widget.apiClient ?? mobileApi;
  final _formKey = GlobalKey<FormState>();
  final _name = TextEditingController();
  final _contact = TextEditingController();
  final _idNumber = TextEditingController();
  final _purpose = TextEditingController();
  final _partySize = TextEditingController(text: '1');
  List<Map<String, dynamic>> _offices = [];
  List<String> _savedReferences = [];
  String? _idType;
  int? _officeId;
  DateTime _visitDate = DateUtils.dateOnly(DateTime.now());
  String? _reference;
  Map<String, dynamic>? _request;
  String? _error;
  bool _loading = true;
  bool _submitting = false;
  Timer? _refreshTimer;

  @override
  void initState() {
    super.initState();
    _reference = widget.initialReference;
    _load();
    _refreshTimer = Timer.periodic(const Duration(seconds: 15), (_) {
      if (_reference != null) _refreshStatus(silent: true);
    });
  }

  @override
  void dispose() {
    _refreshTimer?.cancel();
    _name.dispose();
    _contact.dispose();
    _idNumber.dispose();
    _purpose.dispose();
    _partySize.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() => _loading = true);
    try {
      final offices = await _api.getPublic('mobile/visitor/offices');
      final savedReferences = await _api.readVisitorRequestReferences();
      if (!mounted) return;
      setState(() {
        _offices = _list(offices['data']).map(_map).toList();
        _savedReferences = savedReferences;
        _officeId = _offices.isEmpty ? null : _offices.first['id'] as int;
      });
      if (_reference != null) await _refreshStatus(silent: true);
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.message);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _refreshStatus({bool silent = false}) async {
    final reference = _reference;
    if (reference == null) return;
    if (!silent && mounted) setState(() => _loading = true);
    try {
      final response = await _api.getPublic(
        'mobile/visitor-requests/${Uri.encodeComponent(reference)}',
      );
      if (mounted) {
        setState(() {
          _request = _map(response['data']);
          _error = null;
        });
      }
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.message);
    } finally {
      if (!silent && mounted) setState(() => _loading = false);
    }
  }

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate() || _officeId == null) return;
    setState(() {
      _submitting = true;
      _error = null;
    });
    try {
      final response = await _api.postPublic('mobile/visitor-requests', {
        'name': _name.text.trim(),
        'contact_number': _contact.text.trim(),
        'id_type': _idType,
        'id_number': _idNumber.text.trim(),
        'purpose': _purpose.text.trim(),
        'destination_office_id': _officeId,
        'visit_date': _visitDate.toIso8601String().substring(0, 10),
        'party_size': int.parse(_partySize.text),
      });
      final reference = _map(response['data'])['tracking_code']?.toString();
      if (reference == null || reference.isEmpty) {
        throw const ApiException(
          'The server did not return a visit reference.',
          500,
        );
      }
      await _api.saveVisitorRequestReference(reference);
      final savedReferences = await _api.readVisitorRequestReferences();
      if (!mounted) return;
      setState(() {
        _reference = reference;
        _savedReferences = savedReferences;
      });
      await _refreshStatus();
      if (response['data']['office_warning'] == true && mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
            content: Text(
              'The selected office may be closed on your visit date. Security will review your request.',
            ),
          ),
        );
      }
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.message);
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  Future<void> _chooseDate() async {
    final today = DateUtils.dateOnly(DateTime.now());
    final selected = await showDatePicker(
      context: context,
      initialDate: _visitDate,
      firstDate: today,
      lastDate: today.add(const Duration(days: 30)),
    );
    if (selected != null) setState(() => _visitDate = selected);
  }

  void _startAnotherRequest() {
    setState(() {
      _reference = null;
      _request = null;
      _name.clear();
      _contact.clear();
      _idNumber.clear();
      _purpose.clear();
      _partySize.text = '1';
      _idType = null;
      _visitDate = DateUtils.dateOnly(DateTime.now());
    });
  }

  Future<void> _openSavedRequest(String reference) async {
    setState(() {
      _reference = reference;
      _request = null;
      _loading = true;
      _error = null;
    });
    await _refreshStatus(silent: true);
    if (mounted) setState(() => _loading = false);
  }

  Widget _buildSavedRequests() {
    if (_savedReferences.isEmpty) return const SizedBox.shrink();
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              'Saved visit requests',
              style: Theme.of(context).textTheme.titleMedium,
            ),
            for (var index = 0; index < _savedReferences.length; index++)
              ListTile(
                contentPadding: EdgeInsets.zero,
                title: Text('Request ${index + 1}'),
                subtitle: Text(_savedReferences[index]),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => _openSavedRequest(_savedReferences[index]),
              ),
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final qr = _map(_request?['qr']);
    final pass = _map(_request?['pass']);
    return Scaffold(
      appBar: AppBar(
        title: Text(
          _reference == null ? 'Request a visit' : 'Visitor request status',
        ),
      ),
      body: _loading && _offices.isEmpty
          ? const Center(child: CircularProgressIndicator())
          : ListView(
              padding: const EdgeInsets.all(16),
              children: [
                if (_reference == null) ...[
                  _buildSavedRequests(),
                  _buildForm(),
                ],
                if (_reference != null) ...[
                  Card(
                    child: Padding(
                      padding: const EdgeInsets.all(16),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            _request?['name']?.toString() ?? 'Visitor request',
                            style: Theme.of(context).textTheme.titleLarge,
                          ),
                          Text('Reference: $_reference'),
                          Text('Status: ${_request?['status'] ?? 'Loading'}'),
                          if (_request?['destination'] != null)
                            Text('Office: ${_request!['destination']}'),
                          if (_request?['visit_date'] != null)
                            Text('Visit date: ${_request!['visit_date']}'),
                          if (_request?['purpose'] != null)
                            Text('Purpose: ${_request!['purpose']}'),
                          if (_request?['remarks'] != null)
                            Text('Review note: ${_request!['remarks']}'),
                          if (pass['gate'] != null)
                            Text('Approved gate: ${pass['gate']}'),
                          if (pass['expires_at'] != null)
                            Text('Pass expires: ${pass['expires_at']}'),
                        ],
                      ),
                    ),
                  ),
                  if (qr['token'] != null)
                    Card(
                      child: Padding(
                        padding: const EdgeInsets.all(16),
                        child: Column(
                          children: [
                            const Text(
                              'Show this short-lived QR at the campus gate.',
                            ),
                            const SizedBox(height: 12),
                            QrImageView(
                              data: qr['token'].toString(),
                              size: 240,
                              backgroundColor: Colors.white,
                            ),
                            Text(
                              'QR refreshes automatically. Expires ${qr['expires_at']}',
                            ),
                          ],
                        ),
                      ),
                    ),
                  if (_request?['status'] == 'pending')
                    const Card(
                      child: Padding(
                        padding: EdgeInsets.all(16),
                        child: Text(
                          'Your request is waiting for security review. This page checks for updates automatically.',
                        ),
                      ),
                    ),
                  OutlinedButton.icon(
                    onPressed: _loading ? null : _refreshStatus,
                    icon: const Icon(Icons.refresh),
                    label: const Text('Refresh status'),
                  ),
                  TextButton(
                    onPressed: _startAnotherRequest,
                    child: const Text('New visit request'),
                  ),
                ],
                if (_error != null)
                  Padding(
                    padding: const EdgeInsets.symmetric(vertical: 12),
                    child: Text(
                      _error!,
                      style: TextStyle(
                        color: Theme.of(context).colorScheme.error,
                      ),
                    ),
                  ),
                if (_loading && _request != null)
                  const LinearProgressIndicator(),
              ],
            ),
    );
  }

  Widget _buildForm() => Form(
    key: _formKey,
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        const Text(
          'Submit a visit request for security review. The request is saved to the campus GatePassQR system.',
        ),
        const SizedBox(height: 12),
        TextFormField(
          controller: _name,
          decoration: const InputDecoration(labelText: 'Full name'),
          validator: _required,
        ),
        TextFormField(
          controller: _contact,
          keyboardType: TextInputType.phone,
          decoration: const InputDecoration(labelText: 'Contact number'),
          validator: _required,
        ),
        DropdownButtonFormField<String>(
          initialValue: _idType,
          decoration: const InputDecoration(labelText: 'Valid ID type'),
          items: const [
            DropdownMenuItem(value: 'government', child: Text('Government ID')),
            DropdownMenuItem(value: 'school', child: Text('School ID')),
            DropdownMenuItem(value: 'passport', child: Text('Passport')),
            DropdownMenuItem(value: 'other', child: Text('Other valid ID')),
          ],
          onChanged: (value) => setState(() => _idType = value),
          validator: (value) => value == null ? 'Select an ID type.' : null,
        ),
        TextFormField(
          controller: _idNumber,
          decoration: const InputDecoration(labelText: 'ID number'),
          validator: _required,
        ),
        TextFormField(
          controller: _purpose,
          maxLength: 500,
          decoration: const InputDecoration(labelText: 'Purpose of visit'),
          validator: _required,
        ),
        DropdownButtonFormField<int>(
          initialValue: _officeId,
          isExpanded: true,
          decoration: const InputDecoration(labelText: 'Destination office'),
          items: _offices
              .map(
                (office) => DropdownMenuItem(
                  value: office['id'] as int,
                  child: Text(
                    '${office['name']}${office['status'] == 'active' ? '' : ' (closed)'}',
                  ),
                ),
              )
              .toList(),
          onChanged: (value) => setState(() => _officeId = value),
        ),
        OutlinedButton.icon(
          onPressed: _chooseDate,
          icon: const Icon(Icons.calendar_today),
          label: Text(
            'Visit date: ${_visitDate.toIso8601String().substring(0, 10)}',
          ),
        ),
        TextFormField(
          controller: _partySize,
          keyboardType: TextInputType.number,
          decoration: const InputDecoration(labelText: 'Group headcount'),
          validator: (value) {
            final count = int.tryParse(value ?? '');
            return count == null || count < 1 || count > 50
                ? 'Enter a number from 1 to 50.'
                : null;
          },
        ),
        const SizedBox(height: 16),
        FilledButton.icon(
          onPressed: _submitting || _offices.isEmpty ? null : _submit,
          icon: _submitting
              ? const SizedBox.square(
                  dimension: 18,
                  child: CircularProgressIndicator(strokeWidth: 2),
                )
              : const Icon(Icons.send),
          label: const Text('Submit for review'),
        ),
      ],
    ),
  );

  String? _required(String? value) =>
      value == null || value.trim().isEmpty ? 'This field is required.' : null;
}

class PasswordChangeDialog extends StatefulWidget {
  const PasswordChangeDialog({
    required this.currentPasswordLabel,
    required this.onSubmit,
    super.key,
  });

  final String currentPasswordLabel;
  final Future<Map<String, dynamic>> Function(
    String currentPassword,
    String newPassword,
  )
  onSubmit;

  @override
  State<PasswordChangeDialog> createState() => _PasswordChangeDialogState();
}

class _PasswordChangeDialogState extends State<PasswordChangeDialog> {
  final _currentPassword = TextEditingController();
  final _newPassword = TextEditingController();
  final _confirmation = TextEditingController();
  bool _saving = false;
  String? _error;

  @override
  void dispose() {
    _currentPassword.dispose();
    _newPassword.dispose();
    _confirmation.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (_newPassword.text.length < 12 ||
        _newPassword.text != _confirmation.text) {
      setState(() {
        _error = 'Use 12 or more characters and make both new passwords match.';
      });
      return;
    }
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      await widget.onSubmit(_currentPassword.text, _newPassword.text);
      if (mounted) Navigator.of(context).pop(true);
    } on ApiException catch (error) {
      if (mounted) {
        setState(() {
          _saving = false;
          _error = error.message;
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
    title: const Text('Change password'),
    content: Column(
      mainAxisSize: MainAxisSize.min,
      children: [
        TextField(
          controller: _currentPassword,
          obscureText: true,
          decoration: InputDecoration(labelText: widget.currentPasswordLabel),
        ),
        const SizedBox(height: 10),
        TextField(
          controller: _newPassword,
          obscureText: true,
          decoration: const InputDecoration(
            labelText: 'New password (12+ characters)',
          ),
        ),
        const SizedBox(height: 10),
        TextField(
          controller: _confirmation,
          obscureText: true,
          decoration: const InputDecoration(labelText: 'Confirm new password'),
        ),
        if (_error != null) ...[
          const SizedBox(height: 10),
          Text(
            _error!,
            style: TextStyle(color: Theme.of(context).colorScheme.error),
          ),
        ],
      ],
    ),
    actions: [
      TextButton(
        onPressed: _saving ? null : () => Navigator.of(context).pop(false),
        child: const Text('Cancel'),
      ),
      FilledButton(
        onPressed: _saving ? null : _submit,
        child: _saving
            ? const SizedBox.square(
                dimension: 18,
                child: CircularProgressIndicator(strokeWidth: 2),
              )
            : const Text('Save password'),
      ),
    ],
  );
}

class PasswordResetDialog extends StatefulWidget {
  const PasswordResetDialog({
    required this.initialEmail,
    required this.onSubmit,
    super.key,
  });

  final String initialEmail;
  final Future<Map<String, dynamic>> Function(String email) onSubmit;

  @override
  State<PasswordResetDialog> createState() => _PasswordResetDialogState();
}

class _PasswordResetDialogState extends State<PasswordResetDialog> {
  final _formKey = GlobalKey<FormState>();
  late final TextEditingController _email = TextEditingController(
    text: widget.initialEmail,
  );
  bool _sending = false;
  String? _error;

  @override
  void dispose() {
    _email.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate()) return;
    setState(() {
      _sending = true;
      _error = null;
    });
    try {
      await widget.onSubmit(_email.text.trim());
      if (mounted) Navigator.of(context).pop(true);
    } on ApiException catch (error) {
      if (mounted) {
        setState(() {
          _sending = false;
          _error = error.message;
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
    title: const Text('Reset your password'),
    content: Form(
      key: _formKey,
      child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Text(
            'Enter the email on your campus account. If it is registered, we will send a password reset link.',
          ),
          const SizedBox(height: 16),
          TextFormField(
            controller: _email,
            keyboardType: TextInputType.emailAddress,
            autofillHints: const [AutofillHints.email],
            decoration: const InputDecoration(labelText: 'Email'),
            validator: (value) => value == null || !value.trim().contains('@')
                ? 'Enter a valid email address.'
                : null,
          ),
          if (_error != null) ...[
            const SizedBox(height: 12),
            Text(
              _error!,
              style: TextStyle(color: Theme.of(context).colorScheme.error),
            ),
          ],
        ],
      ),
    ),
    actions: [
      TextButton(
        onPressed: _sending ? null : () => Navigator.of(context).pop(false),
        child: const Text('Cancel'),
      ),
      FilledButton(
        onPressed: _sending ? null : _submit,
        child: _sending
            ? const SizedBox.square(
                dimension: 18,
                child: CircularProgressIndicator(strokeWidth: 2),
              )
            : const Text('Send reset link'),
      ),
    ],
  );
}

class WorkspaceOption {
  const WorkspaceOption({
    required this.id,
    required this.code,
    required this.name,
    required this.type,
  });

  final int id;
  final String code;
  final String name;
  final String type;

  factory WorkspaceOption.fromMap(Map<String, dynamic> data, String type) =>
      WorkspaceOption(
        id: data['id'] as int,
        code: data['code']?.toString() ?? '',
        name: data['name']?.toString() ?? 'Workspace',
        type: type,
      );
}

class HomeScreen extends StatefulWidget {
  const HomeScreen({required this.account, required this.onSignOut, super.key});

  final Map<String, dynamic> account;
  final Future<void> Function() onSignOut;

  @override
  State<HomeScreen> createState() => _HomeScreenState();
}

class _HomeScreenState extends State<HomeScreen> {
  late final Map<String, dynamic> _account = widget.account;
  int _selectedIndex = 0;
  bool _signingOut = false;
  int _unreadNotifications = 0;
  Timer? _notificationRefreshTimer;

  String get _role => _account['role']?.toString() ?? '';

  @override
  void initState() {
    super.initState();
    if (_role == 'security' || _role == 'office') {
      _refreshUnreadNotifications();
      _notificationRefreshTimer = Timer.periodic(
        const Duration(seconds: 30),
        (_) => _refreshUnreadNotifications(),
      );
    }
  }

  @override
  void dispose() {
    _notificationRefreshTimer?.cancel();
    super.dispose();
  }

  Future<void> _refreshUnreadNotifications() async {
    try {
      final response = await mobileApi.get('mobile/$_role/notifications');
      final unreadCount =
          int.tryParse(response['unread_count']?.toString() ?? '') ?? 0;
      if (mounted && unreadCount != _unreadNotifications) {
        setState(() => _unreadNotifications = unreadCount);
      }
    } on ApiException {
      // Keep the last known badge count when the device is temporarily offline.
    }
  }

  Future<void> _signOut() async {
    setState(() => _signingOut = true);
    await widget.onSignOut();
  }

  Future<void> _changePassword() async {
    final changed = await showDialog<bool>(
      context: context,
      builder: (context) => PasswordChangeDialog(
        currentPasswordLabel: 'Current password',
        onSubmit: (currentPassword, newPassword) =>
            mobileApi.put('mobile/password', {
              'current_password': currentPassword,
              'password': newPassword,
              'password_confirmation': newPassword,
            }),
      ),
    );
    if (changed == true && mounted) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Password changed. Sign in again.')),
      );
      await _signOut();
    }
  }

  @override
  Widget build(BuildContext context) {
    late final List<Widget> pages;
    late final List<NavigationDestination> destinations;
    if (_role == 'administrator') {
      pages = [const MobileReportsView(role: 'administrator')];
      destinations = const [
        NavigationDestination(icon: Icon(Icons.assessment), label: 'Reports'),
      ];
    } else if (_role == 'student' ||
        _role == 'faculty' ||
        _role == 'staff' ||
        _role == 'visitor') {
      pages = [QrCredentialView(account: _account)];
      destinations = const [
        NavigationDestination(icon: Icon(Icons.qr_code), label: 'My QR'),
      ];
    } else {
      final scanPath = switch (_role) {
        'security' => 'mobile/security/scan',
        'laboratory' => 'mobile/laboratory/scan',
        'office' => 'mobile/office/scan',
        _ => '',
      };
      pages = [
        ScannerView(
          role: _role,
          scanPath: scanPath,
          scannerUserId: _account['id'] as int,
        ),
        if (_role == 'security')
          VisitorRequestsView()
        else if (_role == 'office')
          OfficeVisitorsView()
        else
          const ActiveAttendanceView(),
        ActivityListView(role: _role, kind: 'history'),
        if (_role == 'security' || _role == 'office')
          ActivityListView(role: _role, kind: 'notifications'),
      ];
      destinations = [
        const NavigationDestination(
          icon: Icon(Icons.qr_code_scanner),
          label: 'Scan',
        ),
        NavigationDestination(
          icon: Icon(
            _role == 'security'
                ? Icons.fact_check
                : _role == 'office'
                ? Icons.people_alt
                : Icons.groups,
          ),
          label: _role == 'security'
              ? 'Requests'
              : _role == 'office'
              ? 'Visitors'
              : 'Inside',
        ),
        const NavigationDestination(
          icon: Icon(Icons.history),
          label: 'History',
        ),
        if (_role == 'security' || _role == 'office')
          NavigationDestination(
            icon: Badge(
              isLabelVisible: _unreadNotifications > 0,
              label: Text(
                _unreadNotifications > 99 ? '99+' : '$_unreadNotifications',
              ),
              child: const Icon(Icons.notifications),
            ),
            label: 'Alerts',
          ),
      ];
      if (['security', 'laboratory', 'office'].contains(_role)) {
        pages.add(MobileReportsView(role: _role));
        destinations.add(
          const NavigationDestination(
            icon: Icon(Icons.assessment),
            label: 'Reports',
          ),
        );
      }
    }

    if (_selectedIndex >= pages.length) _selectedIndex = 0;
    final workspace = _map(_account['workspace']);
    final workspaceName = workspace['name']?.toString();

    return Scaffold(
      appBar: AppBar(
        title: Text(
          workspaceName == null || workspaceName.isEmpty
              ? 'GatePassQR'
              : workspaceName,
        ),
        actions: [
          IconButton(
            tooltip: 'Change password',
            onPressed: _signingOut ? null : _changePassword,
            icon: const Icon(Icons.password),
          ),
          IconButton(
            tooltip: 'Sign out',
            onPressed: _signingOut ? null : _signOut,
            icon: _signingOut
                ? const SizedBox.square(
                    dimension: 20,
                    child: CircularProgressIndicator(strokeWidth: 2),
                  )
                : const Icon(Icons.logout),
          ),
        ],
      ),
      body: IndexedStack(index: _selectedIndex, children: pages),
      bottomNavigationBar: NavigationBar(
        selectedIndex: _selectedIndex,
        destinations: destinations,
        onDestinationSelected: (index) {
          setState(() => _selectedIndex = index);
          if ((_role == 'security' || _role == 'office') && index == 3) {
            _refreshUnreadNotifications();
          }
        },
      ),
    );
  }
}

class MobileReportsView extends StatefulWidget {
  const MobileReportsView({required this.role, this.apiClient, super.key});

  final String role;
  final MobileApiClient? apiClient;

  @override
  State<MobileReportsView> createState() => _MobileReportsViewState();
}

class _MobileReportsViewState extends State<MobileReportsView> {
  late final MobileApiClient _api = widget.apiClient ?? mobileApi;
  List<String> _reportTypes = [];
  String? _selectedReportType;
  Map<String, dynamic> _filterOptions = {};
  Map<String, dynamic> _report = {};
  bool _loading = true;
  String? _error;
  int? _officeId;
  int? _securityPersonnelId;
  int? _officePersonnelId;
  String? _status;
  late final TextEditingController _visitor = TextEditingController();
  late final TextEditingController _location = TextEditingController();
  late final TextEditingController _from = TextEditingController(
    text: '${DateTime.now().toIso8601String().substring(0, 7)}-01',
  );
  late final TextEditingController _to = TextEditingController(
    text: DateTime.now().toIso8601String().substring(0, 10),
  );

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _from.dispose();
    _to.dispose();
    _visitor.dispose();
    _location.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final reportType =
        _selectedReportType ??
        switch (widget.role) {
          'office' => 'visitor_summary',
          'laboratory' => 'occupancy',
          _ => 'visitor_summary',
        };
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final queryParameters = <String, String>{
        'report_type': reportType,
        'from': _from.text,
        'to': _to.text,
        if (_location.text.trim().isNotEmpty) 'location': _location.text.trim(),
        if (_visitor.text.trim().isNotEmpty) 'visitor': _visitor.text.trim(),
        if (_officeId != null) 'office_id': _officeId.toString(),
        if (_securityPersonnelId != null)
          'security_personnel_id': _securityPersonnelId.toString(),
        if (_officePersonnelId != null)
          'office_personnel_id': _officePersonnelId.toString(),
      };
      if (_status != null) queryParameters['status'] = _status.toString();
      final query = Uri(queryParameters: queryParameters).query;
      final response = await _api.get('mobile/reports?$query');
      if (!mounted) return;
      setState(() {
        _reportTypes = _list(
          response['report_types'],
        ).map((type) => type.toString()).toList();
        _filterOptions = _map(response['filter_options']);
        _selectedReportType = reportType;
        _report = _map(response['data']);
      });
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.message);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  String _label(String value) => switch (value) {
    'occupancy' => 'Occupancy',
    'visitor_summary' => 'Visitor summary',
    'gate_report' => 'Gate report',
    'office_report' => 'Office report',
    'visitor_journey' => 'Visitor journey',
    'incident_log' => 'Incident log',
    _ => value,
  };

  List<Map<String, dynamic>> _options(String key) =>
      _list(_filterOptions[key]).map(_map).toList();

  Widget _integerFilter({
    required String label,
    required int? selectedId,
    required List<Map<String, dynamic>> options,
    required ValueChanged<int?> onChanged,
  }) => DropdownButtonFormField<int>(
    initialValue: selectedId ?? 0,
    isExpanded: true,
    decoration: InputDecoration(labelText: label),
    items: [
      DropdownMenuItem<int>(value: 0, child: Text('All $label')),
      ...options.map(
        (option) => DropdownMenuItem<int>(
          value: int.parse(option['id'].toString()),
          child: Text(option['name'].toString()),
        ),
      ),
    ],
    onChanged: (value) => onChanged(value == null || value == 0 ? null : value),
  );

  Widget _administratorVisitorFilters() {
    final statuses = _list(
      _filterOptions['statuses'],
    ).map((status) => status.toString()).toList();
    return Column(
      children: [
        TextField(
          controller: _visitor,
          decoration: const InputDecoration(labelText: 'Visitor name or ID'),
        ),
        _integerFilter(
          label: 'Office',
          selectedId: _officeId,
          options: _options('offices'),
          onChanged: (value) => setState(() => _officeId = value),
        ),
        DropdownButtonFormField<String>(
          initialValue: _status ?? '',
          isExpanded: true,
          decoration: const InputDecoration(labelText: 'Visit status'),
          items: [
            const DropdownMenuItem<String>(
              value: '',
              child: Text('All statuses'),
            ),
            ...statuses.map(
              (status) => DropdownMenuItem<String>(
                value: status,
                child: Text(status.replaceAll('_', ' ')),
              ),
            ),
          ],
          onChanged: (value) => setState(
            () => _status = value == null || value.isEmpty ? null : value,
          ),
        ),
        _integerFilter(
          label: 'Security personnel',
          selectedId: _securityPersonnelId,
          options: _options('security_personnel'),
          onChanged: (value) => setState(() => _securityPersonnelId = value),
        ),
        _integerFilter(
          label: 'Office personnel',
          selectedId: _officePersonnelId,
          options: _options('office_personnel'),
          onChanged: (value) => setState(() => _officePersonnelId = value),
        ),
      ],
    );
  }

  @override
  Widget build(BuildContext context) {
    final headers = _list(
      _report['headers'],
    ).map((item) => item.toString()).toList();
    final rows = _list(_report['rows']);
    return RefreshIndicator(
      onRefresh: _load,
      child: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          if (_reportTypes.isNotEmpty)
            DropdownButtonFormField<String>(
              initialValue: _selectedReportType,
              decoration: const InputDecoration(labelText: 'Report'),
              items: _reportTypes
                  .map(
                    (type) => DropdownMenuItem(
                      value: type,
                      child: Text(_label(type)),
                    ),
                  )
                  .toList(),
              onChanged: (value) {
                if (value != null) {
                  setState(() => _selectedReportType = value);
                  _load();
                }
              },
            ),
          if (widget.role != 'laboratory')
            TextField(
              controller: _location,
              decoration: const InputDecoration(
                labelText: 'Gate, room, or office',
              ),
            ),
          if (widget.role == 'administrator' &&
              [
                'visitor_summary',
                'gate_report',
                'office_report',
                'visitor_journey',
              ].contains(_selectedReportType))
            _administratorVisitorFilters(),
          Row(
            children: [
              Expanded(
                child: TextField(
                  controller: _from,
                  decoration: const InputDecoration(
                    labelText: 'From (YYYY-MM-DD)',
                  ),
                ),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: TextField(
                  controller: _to,
                  decoration: const InputDecoration(
                    labelText: 'To (YYYY-MM-DD)',
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 12),
          FilledButton.icon(
            onPressed: _loading ? null : _load,
            icon: const Icon(Icons.filter_alt),
            label: const Text('Load report'),
          ),
          if (_loading)
            const Padding(
              padding: EdgeInsets.all(24),
              child: Center(child: CircularProgressIndicator()),
            ),
          if (_error != null)
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 12),
              child: Text(
                _error!,
                style: TextStyle(color: Theme.of(context).colorScheme.error),
              ),
            ),
          if (!_loading && _error == null) ...[
            Card(
              child: ListTile(
                title: const Text('Matching records'),
                trailing: Text((_report['total'] ?? 0).toString()),
              ),
            ),
            if (rows.isEmpty)
              const Padding(
                padding: EdgeInsets.all(24),
                child: Center(child: Text('No records match this date range.')),
              ),
            ...rows.map((row) {
              final values = _list(row);
              return Card(
                child: Padding(
                  padding: const EdgeInsets.all(14),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      for (
                        var index = 0;
                        index < values.length && index < headers.length;
                        index++
                      )
                        Padding(
                          padding: const EdgeInsets.symmetric(vertical: 2),
                          child: Text('${headers[index]}: ${values[index]}'),
                        ),
                    ],
                  ),
                ),
              );
            }),
          ],
        ],
      ),
    );
  }
}

class QrCredentialView extends StatefulWidget {
  const QrCredentialView({required this.account, super.key});

  final Map<String, dynamic> account;

  @override
  State<QrCredentialView> createState() => _QrCredentialViewState();
}

class _QrCredentialViewState extends State<QrCredentialView> {
  Timer? _refreshTimer;
  Map<String, dynamic>? _credential;
  String? _error;
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    _refresh();
    _refreshTimer = Timer.periodic(
      const Duration(seconds: 20),
      (_) => _refresh(silent: true),
    );
  }

  @override
  void dispose() {
    _refreshTimer?.cancel();
    super.dispose();
  }

  Future<void> _refresh({bool silent = false}) async {
    if (!silent && mounted) setState(() => _loading = true);
    try {
      final response = await mobileApi.get('mobile/qr-code');
      if (mounted) {
        setState(() {
          _credential = _map(response['data']);
          _error = null;
          _loading = false;
        });
      }
    } on ApiException catch (error) {
      if (mounted) {
        setState(() {
          _error = error.message;
          _loading = false;
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final account = widget.account;
    final token = _credential?['token']?.toString();
    final type = account['role']?.toString() ?? 'account';
    final pass = _map(_credential?['visitor']);
    return ListView(
      padding: const EdgeInsets.all(20),
      children: [
        Card(
          child: Padding(
            padding: const EdgeInsets.all(20),
            child: Column(
              children: [
                CircleAvatar(
                  radius: 30,
                  child: Text(_initial(account['name']?.toString())),
                ),
                const SizedBox(height: 12),
                Text(
                  account['name']?.toString() ?? 'Campus account',
                  style: Theme.of(context).textTheme.titleLarge,
                ),
                Text(type[0].toUpperCase() + type.substring(1)),
                if (account['id_number'] != null)
                  Text('Reference: ${account['id_number']}'),
                Text('Account status: ${account['status'] ?? 'active'}'),
                if (pass['destination'] != null)
                  Text('Destination: ${pass['destination']}'),
                if (pass['pass_status'] != null)
                  Text('Pass status: ${pass['pass_status']}'),
              ],
            ),
          ),
        ),
        const SizedBox(height: 14),
        Card(
          child: Padding(
            padding: const EdgeInsets.all(20),
            child: Column(
              children: [
                if (_loading && token == null)
                  const SizedBox(
                    height: 260,
                    child: Center(child: CircularProgressIndicator()),
                  )
                else if (token != null)
                  QrImageView(
                    data: token,
                    size: 250,
                    backgroundColor: Colors.white,
                  )
                else
                  const SizedBox(
                    height: 220,
                    child: Center(
                      child: Text('No active QR credential is available.'),
                    ),
                  ),
                if (_error != null)
                  Text(
                    _error!,
                    style: TextStyle(
                      color: Theme.of(context).colorScheme.error,
                    ),
                  ),
                Text(
                  'QR credential refreshes every 20 seconds.',
                  style: Theme.of(context).textTheme.bodySmall,
                ),
                if (_credential?['expires_at'] != null)
                  Text('Current token expires ${_credential!['expires_at']}'),
                const SizedBox(height: 12),
                OutlinedButton.icon(
                  onPressed: _loading ? null : _refresh,
                  icon: const Icon(Icons.refresh),
                  label: const Text('Refresh QR'),
                ),
              ],
            ),
          ),
        ),
      ],
    );
  }
}

class ScannerView extends StatefulWidget {
  const ScannerView({
    required this.role,
    required this.scanPath,
    required this.scannerUserId,
    super.key,
  });

  final String role;
  final String scanPath;
  final int scannerUserId;

  @override
  State<ScannerView> createState() => _ScannerViewState();
}

class _ScannerViewState extends State<ScannerView> {
  List<Map<String, dynamic>> _gates = [];
  Map<String, dynamic> _workspace = {};
  int? _selectedGateId;
  final Set<String> _checkedSafetyItems = {};
  Map<String, dynamic>? _pendingScan;
  bool _loading = true;
  bool _busy = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _loadScannerContext();
  }

  Future<void> _loadScannerContext() async {
    try {
      if (widget.role == 'security') {
        final response = await mobileApi.get('mobile/security/gates');
        _gates = _list(response['data']).map(_map).toList();
        if (_gates.isNotEmpty) _selectedGateId = _gates.first['id'] as int;
      } else if (widget.role == 'laboratory') {
        final response = await mobileApi.get('mobile/laboratory/workspace');
        _workspace = _map(response['data']);
      } else if (widget.role == 'office') {
        final response = await mobileApi.get('mobile/office/workspace');
        _workspace = _map(response['data']);
      }
      _pendingScan = await mobileApi.readPendingScan(widget.scannerUserId);
    } on ApiException catch (error) {
      _error = error.message;
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _openScanner() async {
    if (widget.role == 'laboratory') {
      final requiredItems = _safetyChecklist(
        _workspace['safety_checklist'],
      ).keys.toSet();
      if (!_checkedSafetyItems.containsAll(requiredItems)) {
        setState(
          () => _error =
              'Confirm each required safety item before scanning a laboratory entry.',
        );
        return;
      }
    }
    final token = await showModalBottomSheet<String>(
      context: context,
      isScrollControlled: true,
      builder: (context) => const _CameraSheet(),
    );
    if (token == null || token.isEmpty || !mounted) return;
    await _validateAndConfirm(token);
  }

  Future<void> _validateAndConfirm(String token) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final result = await mobileApi.post('mobile/qr/validate', {
        'token': token,
      });
      final person = _map(result['person']);
      final isVisitor = result['credential_type'] == 'gate_pass';
      final isSecurity = widget.role == 'security';
      final gateStatus = person['gate_status']?.toString();
      final officeStatus = person['office_status']?.toString();
      final campusExitReady =
          isVisitor && gateStatus == 'inside' && officeStatus == 'done';
      final campusEntryReady = isVisitor && gateStatus == 'not_entered';
      final campusExitBlocked =
          isVisitor && gateStatus == 'inside' && officeStatus != 'done';
      final visitAlreadyExited = isVisitor && gateStatus == 'exited';
      final scanActionLabel = isSecurity && campusExitReady
          ? 'Confirm Campus Exit'
          : isSecurity && campusEntryReady
          ? 'Approve Campus Entry'
          : isSecurity && (campusExitBlocked || visitAlreadyExited)
          ? 'Scan Not Available'
          : 'Confirm scan';
      if (!mounted) return;
      final confirmed = await showDialog<bool>(
        context: context,
        builder: (context) => AlertDialog(
          title: Text(person['name']?.toString() ?? 'QR validated'),
          content: Text(
            [
              'Type: ${person['user_type'] ?? result['credential_type'] ?? 'unknown'}',
              if (person['id_number'] != null) 'ID: ${person['id_number']}',
              if (person['department'] != null)
                'Department: ${person['department']}',
              if (person['destination'] != null)
                'Office: ${person['destination']}',
              if (person['purpose'] != null) 'Purpose: ${person['purpose']}',
              if (person['status'] != null) 'Status: ${person['status']}',
              if (person['gate_status'] != null)
                'Gate status: ${person['gate_status']}',
              if (person['office_status'] != null)
                'Office status: ${person['office_status']}',
              if (campusExitBlocked)
                'The designated office must mark this visit DONE before campus exit.',
              if (visitAlreadyExited) 'This visit has already exited campus.',
            ].join('\n'),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(context, false),
              child: const Text('Cancel'),
            ),
            FilledButton(
              onPressed: campusExitBlocked || visitAlreadyExited
                  ? null
                  : () => Navigator.pop(context, true),
              child: Text(scanActionLabel),
            ),
          ],
        ),
      );
      if (confirmed == true && mounted) await _submitScan(token);
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.message);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _submitScan(
    String token, {
    Map<String, dynamic>? payload,
    String? path,
  }) async {
    final selectedPath = path ?? widget.scanPath;
    final scanPayload =
        payload ??
        <String, dynamic>{
          'token': token,
          'deviceId': await mobileApi.deviceId(),
          'scanId': mobileApi.newScanId(),
          if (widget.role == 'security') ...{
            'zone': 'campus',
            'location': _selectedGate?['name'] ?? 'Campus Gate',
            'gateId': _selectedGateId,
          },
          if (widget.role == 'laboratory') ...{
            'safety_checklist': _checkedSafetyItems.toList(),
          },
        };
    await mobileApi.savePendingScan(
      widget.scannerUserId,
      selectedPath,
      scanPayload,
    );
    setState(() {
      _busy = true;
      _pendingScan = {'path': selectedPath, 'payload': scanPayload};
    });
    try {
      Map<String, dynamic> result;
      try {
        result = await mobileApi.post(selectedPath, scanPayload);
      } on ApiException catch (error) {
        if (error.statusCode != 428 || widget.role != 'security') rethrow;
        if (!mounted) return;
        final physicalIdConfirmed = await showDialog<bool>(
          context: context,
          builder: (context) => AlertDialog(
            title: const Text('Confirm visitor ID'),
            content: const Text(
              'Check the visitor’s physical identification before allowing gate entry.',
            ),
            actions: [
              TextButton(
                onPressed: () => Navigator.pop(context, false),
                child: const Text('Cancel'),
              ),
              FilledButton(
                onPressed: () => Navigator.pop(context, true),
                child: const Text('ID checked'),
              ),
            ],
          ),
        );
        if (physicalIdConfirmed != true) {
          await mobileApi.clearPendingScan(widget.scannerUserId);
          if (mounted) setState(() => _pendingScan = null);
          return;
        }
        scanPayload['physical_id_check'] = 'passed';
        await mobileApi.savePendingScan(
          widget.scannerUserId,
          selectedPath,
          scanPayload,
        );
        result = await mobileApi.post(selectedPath, scanPayload);
      }
      await mobileApi.clearPendingScan(widget.scannerUserId);
      if (!mounted) return;
      setState(() {
        _pendingScan = null;
        _error = null;
        if (widget.role == 'laboratory') _checkedSafetyItems.clear();
      });
      _showMessage(
        result['message']?.toString() ??
            'Scan recorded: ${result['direction'] ?? 'complete'}.',
      );
    } on ApiException catch (error) {
      if (error.statusCode != 0 && error.statusCode < 500) {
        await mobileApi.clearPendingScan(widget.scannerUserId);
        if (mounted) setState(() => _pendingScan = null);
      }
      if (mounted) {
        setState(
          () => _error =
              '${error.message} ${error.statusCode == 0 ? 'The scan is saved on this device; retry it when online or rescan if the QR has expired.' : ''}',
        );
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Map<String, dynamic>? get _selectedGate {
    for (final gate in _gates) {
      if (gate['id'] == _selectedGateId) return gate;
    }
    return null;
  }

  Future<void> _retryPending() async {
    final pending =
        _pendingScan ?? await mobileApi.readPendingScan(widget.scannerUserId);
    if (pending == null) return;
    final path = pending['path']?.toString();
    final payload = _map(pending['payload']);
    if (path == null || payload.isEmpty) {
      await mobileApi.clearPendingScan(widget.scannerUserId);
      setState(() => _pendingScan = null);
      return;
    }
    await _submitScan(
      payload['token']?.toString() ?? '',
      payload: payload,
      path: path,
    );
  }

  void _showMessage(String message) {
    ScaffoldMessenger.of(
      context,
    ).showSnackBar(SnackBar(content: Text(message)));
  }

  Future<void> _enterExternalScannerToken() async {
    final input = TextEditingController();
    final token = await showDialog<String>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('External QR scanner'),
        content: TextField(
          controller: input,
          autofocus: true,
          decoration: const InputDecoration(labelText: 'Scan or paste token'),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context),
            child: const Text('Cancel'),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(context, input.text.trim()),
            child: const Text('Validate'),
          ),
        ],
      ),
    );
    input.dispose();
    if (token != null && token.isNotEmpty && mounted) {
      await _validateAndConfirm(token);
    }
  }

  @override
  Widget build(BuildContext context) {
    if (_loading) return const Center(child: CircularProgressIndicator());
    final safetyItems = _safetyChecklist(_workspace['safety_checklist']);
    return ListView(
      padding: const EdgeInsets.all(20),
      children: [
        Card(
          child: ListTile(
            leading: const Icon(Icons.shield_outlined),
            title: Text(_workspace['name']?.toString() ?? 'Campus Security'),
            subtitle: Text(
              widget.role == 'security'
                  ? 'Mobile security scanner'
                  : 'Authenticated ${widget.role} scanner',
            ),
          ),
        ),
        if (widget.role == 'security') ...[
          const SizedBox(height: 12),
          DropdownButtonFormField<int>(
            initialValue: _selectedGateId,
            decoration: const InputDecoration(labelText: 'Campus gate'),
            items: _gates
                .map(
                  (gate) => DropdownMenuItem(
                    value: gate['id'] as int,
                    child: Text(gate['name'].toString()),
                  ),
                )
                .toList(),
            onChanged: (value) => setState(() => _selectedGateId = value),
          ),
        ],
        if (widget.role == 'laboratory') ...[
          const SizedBox(height: 12),
          Text(
            'Confirm required safety equipment is present:',
            style: Theme.of(context).textTheme.titleSmall,
          ),
          ...safetyItems.entries.map(
            (entry) => CheckboxListTile(
              value: _checkedSafetyItems.contains(entry.key),
              title: Text(entry.value.toString()),
              contentPadding: EdgeInsets.zero,
              onChanged: (checked) => setState(() {
                if (checked == true) {
                  _checkedSafetyItems.add(entry.key);
                } else {
                  _checkedSafetyItems.remove(entry.key);
                }
              }),
            ),
          ),
        ],
        const SizedBox(height: 18),
        FilledButton.icon(
          onPressed:
              _busy ||
                  _pendingScan != null ||
                  (widget.role == 'security' && _selectedGateId == null)
              ? null
              : _openScanner,
          icon: _busy
              ? const SizedBox.square(
                  dimension: 18,
                  child: CircularProgressIndicator(strokeWidth: 2),
                )
              : const Icon(Icons.qr_code_scanner),
          label: const Text('Open camera scanner'),
        ),
        if (_pendingScan != null) ...[
          const SizedBox(height: 10),
          OutlinedButton.icon(
            onPressed: _busy ? null : _retryPending,
            icon: const Icon(Icons.sync),
            label: const Text('Retry saved scan'),
          ),
        ],
        TextButton.icon(
          onPressed: _busy ? null : _enterExternalScannerToken,
          icon: const Icon(Icons.keyboard),
          label: const Text('Use connected QR scanner'),
        ),
        if (_error != null) ...[
          const SizedBox(height: 14),
          Text(
            _error!,
            style: TextStyle(color: Theme.of(context).colorScheme.error),
          ),
        ],
        const SizedBox(height: 14),
        const Text(
          'The server validates each QR and records the result in the shared GatePassQR database.',
        ),
      ],
    );
  }
}

class _CameraSheet extends StatefulWidget {
  const _CameraSheet();

  @override
  State<_CameraSheet> createState() => _CameraSheetState();
}

class _CameraSheetState extends State<_CameraSheet>
    with WidgetsBindingObserver {
  final MobileScannerController _controller = MobileScannerController(
    autoStart: false,
  );
  bool _captured = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    unawaited(_controller.start());
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (!_controller.value.hasCameraPermission) return;
    switch (state) {
      case AppLifecycleState.detached:
      case AppLifecycleState.hidden:
      case AppLifecycleState.paused:
      case AppLifecycleState.inactive:
        unawaited(_controller.stop());
      case AppLifecycleState.resumed:
        unawaited(_controller.start());
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    unawaited(_controller.dispose());
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return SafeArea(
      child: SizedBox(
        height: MediaQuery.sizeOf(context).height * .76,
        child: Column(
          children: [
            ListTile(
              title: const Text('Scan GatePassQR credential'),
              trailing: IconButton(
                onPressed: () => Navigator.pop(context),
                icon: const Icon(Icons.close),
              ),
            ),
            Expanded(
              child: MobileScanner(
                controller: _controller,
                onDetect: (capture) {
                  if (_captured || capture.barcodes.isEmpty) return;
                  final value = capture.barcodes.first.rawValue;
                  if (value == null || value.isEmpty) return;
                  _captured = true;
                  Navigator.pop(context, value);
                },
                errorBuilder: (context, error) => Center(
                  child: Padding(
                    padding: const EdgeInsets.all(24),
                    child: Text(
                      error.errorCode == MobileScannerErrorCode.permissionDenied
                          ? 'Camera permission is required. Enable it in device settings, then reopen the scanner.'
                          : 'Camera scanner unavailable: ${error.errorCode.name}',
                      textAlign: TextAlign.center,
                    ),
                  ),
                ),
              ),
            ),
            const Padding(
              padding: EdgeInsets.all(12),
              child: Text('Place the QR inside the camera view.'),
            ),
          ],
        ),
      ),
    );
  }
}

class VisitorRequestsView extends StatefulWidget {
  const VisitorRequestsView({super.key});

  @override
  State<VisitorRequestsView> createState() => _VisitorRequestsViewState();
}

class _VisitorRequestsViewState extends State<VisitorRequestsView> {
  List<Map<String, dynamic>> _requests = [];
  List<Map<String, dynamic>> _gates = [];
  int? _selectedGateId;
  bool _loading = true;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final results = await Future.wait([
        mobileApi.get('mobile/security/visitor-requests'),
        mobileApi.get('mobile/security/gates'),
      ]);
      if (!mounted) return;
      setState(() {
        _requests = _list(results[0]['data']).map(_map).toList();
        _gates = _list(results[1]['data']).map(_map).toList();
        if (!_gates.any((gate) => gate['id'] == _selectedGateId)) {
          _selectedGateId = _gates.isEmpty ? null : _gates.first['id'] as int;
        }
        _error = null;
      });
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.message);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _decide(Map<String, dynamic> request, bool approve) async {
    Map<String, dynamic>? gate;
    for (final item in _gates) {
      if (item['id'] == _selectedGateId) gate = item;
    }
    if (approve && gate == null) return;
    final remarks = TextEditingController();
    if (!approve) {
      final confirmed = await showDialog<bool>(
        context: context,
        builder: (context) => AlertDialog(
          title: const Text('Reject visitor request'),
          content: TextField(
            controller: remarks,
            minLines: 2,
            maxLines: 4,
            decoration: const InputDecoration(labelText: 'Reason'),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(context, false),
              child: const Text('Cancel'),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(context, true),
              child: const Text('Reject'),
            ),
          ],
        ),
      );
      if (confirmed != true) {
        remarks.dispose();
        return;
      }
      if (remarks.text.trim().length < 8) {
        remarks.dispose();
        if (mounted) {
          ScaffoldMessenger.of(context).showSnackBar(
            const SnackBar(
              content: Text(
                'Enter a rejection reason of at least 8 characters.',
              ),
            ),
          );
        }
        return;
      }
    }
    try {
      await mobileApi
          .post('mobile/security/visitor-requests/${request['id']}/decision', {
            'decision': approve ? 'approved' : 'rejected',
            if (approve) 'allowed_gate_id': gate!['id'],
            if (!approve) 'remarks': remarks.text.trim(),
          });
      await _load();
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.message);
    } finally {
      remarks.dispose();
    }
  }

  @override
  Widget build(BuildContext context) => _refreshableList(
    loading: _loading,
    error: _error,
    items: [
      if (_gates.isNotEmpty)
        Card(
          child: Padding(
            padding: const EdgeInsets.all(12),
            child: DropdownButtonFormField<int>(
              initialValue: _selectedGateId,
              decoration: const InputDecoration(
                labelText: 'Gate for approved passes',
              ),
              items: _gates
                  .map(
                    (gate) => DropdownMenuItem(
                      value: gate['id'] as int,
                      child: Text(gate['name'].toString()),
                    ),
                  )
                  .toList(),
              onChanged: (value) => setState(() => _selectedGateId = value),
            ),
          ),
        ),
      if (_requests.isEmpty)
        const Padding(
          padding: EdgeInsets.all(24),
          child: Center(child: Text('No pending visitor requests.')),
        ),
      ..._requests.map(
        (request) => Card(
          child: Padding(
            padding: const EdgeInsets.all(14),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  request['name']?.toString() ?? 'Visitor',
                  style: Theme.of(context).textTheme.titleMedium,
                ),
                Text(
                  'Destination: ${request['destination'] ?? 'Not specified'}',
                ),
                Text('Purpose: ${request['purpose'] ?? 'Not specified'}'),
                Text('Visit date: ${request['visit_date'] ?? ''}'),
                Row(
                  children: [
                    TextButton(
                      onPressed: () => _decide(request, false),
                      child: const Text('Reject'),
                    ),
                    const Spacer(),
                    FilledButton(
                      onPressed: _gates.isEmpty
                          ? null
                          : () => _decide(request, true),
                      child: const Text('Approve'),
                    ),
                  ],
                ),
              ],
            ),
          ),
        ),
      ),
    ],
    onRefresh: _load,
    emptyMessage: 'No pending visitor requests.',
  );
}

class OfficeVisitorsView extends StatefulWidget {
  const OfficeVisitorsView({super.key});

  @override
  State<OfficeVisitorsView> createState() => _OfficeVisitorsViewState();
}

class _OfficeVisitorsViewState extends State<OfficeVisitorsView> {
  List<Map<String, dynamic>> _visitors = [];
  bool _loading = true;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final response = await mobileApi.get('mobile/office/incoming-visitors');
      if (mounted) {
        setState(() {
          _visitors = _list(response['data']).map(_map).toList();
          _error = null;
        });
      }
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.message);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _complete(Map<String, dynamic> visitor) async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('Complete visitor transaction?'),
        content: Text(
          'Mark ${visitor['name']} as done and notify security that they are ready to exit?',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: const Text('Cancel'),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(context, true),
            child: const Text('Mark done'),
          ),
        ],
      ),
    );
    if (confirmed != true) return;
    try {
      await mobileApi.post('mobile/office/visitors/${visitor['id']}/complete', {
        'deviceId': await mobileApi.deviceId(),
        'scanId': mobileApi.newScanId(),
      });
      await _load();
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.message);
    }
  }

  @override
  Widget build(BuildContext context) => _refreshableList(
    loading: _loading,
    error: _error,
    items: _visitors
        .map(
          (visitor) => Card(
            child: ListTile(
              title: Text(visitor['name']?.toString() ?? 'Visitor'),
              subtitle: Text(
                '${visitor['purpose'] ?? 'Visit'}\nStatus: ${visitor['office_status'] ?? visitor['status'] ?? ''}',
              ),
              isThreeLine: true,
              trailing: visitor['office_status'] == 'in_process'
                  ? IconButton(
                      tooltip: 'Mark done',
                      icon: const Icon(Icons.check_circle_outline),
                      onPressed: () => _complete(visitor),
                    )
                  : null,
            ),
          ),
        )
        .toList(),
    onRefresh: _load,
    emptyMessage: 'No visitors are assigned to this office.',
  );
}

class ActiveAttendanceView extends StatefulWidget {
  const ActiveAttendanceView({super.key});

  @override
  State<ActiveAttendanceView> createState() => _ActiveAttendanceViewState();
}

class _ActiveAttendanceViewState extends State<ActiveAttendanceView> {
  List<Map<String, dynamic>> _records = [];
  bool _loading = true;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final response = await mobileApi.get(
        'mobile/laboratory/active-attendance',
      );
      if (mounted) {
        setState(() {
          _records = _list(response['data']).map(_map).toList();
          _error = null;
        });
      }
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.message);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) => _refreshableList(
    loading: _loading,
    error: _error,
    items: _records
        .map(
          (record) => Card(
            child: ListTile(
              title: Text(
                record['full_name']?.toString() ?? 'Active attendance',
              ),
              subtitle: Text(
                '${record['person_id_number'] ?? ''} · ${record['identification_type'] ?? ''}\nEntered: ${record['entered_at'] ?? ''}',
              ),
              isThreeLine: true,
            ),
          ),
        )
        .toList(),
    onRefresh: _load,
    emptyMessage: 'No active laboratory attendance.',
  );
}

class ActivityListView extends StatefulWidget {
  const ActivityListView({required this.role, required this.kind, super.key});

  final String role;
  final String kind;

  @override
  State<ActivityListView> createState() => _ActivityListViewState();
}

class _ActivityListViewState extends State<ActivityListView> {
  List<Map<String, dynamic>> _records = [];
  bool _loading = true;
  String? _error;

  String get _path {
    if (widget.kind == 'notifications') {
      return 'mobile/${widget.role}/notifications';
    }
    return switch (widget.role) {
      'security' => 'mobile/security/scan-history',
      'laboratory' => 'mobile/laboratory/scan-history',
      'office' => 'mobile/office/scan-history',
      _ => '',
    };
  }

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final response = await mobileApi.get(_path);
      if (mounted) {
        setState(() {
          _records = _list(response['data']).map(_map).toList();
          _error = null;
        });
      }
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.message);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _markRead(Map<String, dynamic> alert) async {
    try {
      await mobileApi.post(
        'mobile/${widget.role}/notifications/${alert['id']}/read',
      );
      await _load();
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.message);
    }
  }

  @override
  Widget build(BuildContext context) => _refreshableList(
    loading: _loading,
    error: _error,
    items: _records.map((record) {
      if (widget.kind == 'notifications') {
        return Card(
          child: ListTile(
            leading: Icon(
              record['read_at'] == null
                  ? Icons.notifications_active
                  : Icons.notifications_none,
            ),
            title: Text(
              record['message']?.toString() ??
                  record['type']?.toString() ??
                  'Notification',
            ),
            subtitle: Text(
              '${record['priority'] ?? ''} · ${record['created_at'] ?? ''}',
            ),
            trailing: record['read_at'] == null
                ? IconButton(
                    icon: const Icon(Icons.done),
                    tooltip: 'Mark read',
                    onPressed: () => _markRead(record),
                  )
                : null,
          ),
        );
      }
      return Card(
        child: ListTile(
          leading: Icon(
            record['result'] == 'allowed'
                ? Icons.check_circle_outline
                : Icons.block,
          ),
          title: Text(record['person']?.toString() ?? 'Scan activity'),
          subtitle: Text(
            [
              if (record['id_number'] != null) record['id_number'].toString(),
              if (record['user_type'] != null) record['user_type'].toString(),
              if (record['direction'] != null) record['direction'].toString(),
              if (record['result'] != null) record['result'].toString(),
              if (record['location'] != null) record['location'].toString(),
              if (record['scanned_at'] != null) record['scanned_at'].toString(),
            ].join(' · '),
          ),
        ),
      );
    }).toList(),
    onRefresh: _load,
    emptyMessage: widget.kind == 'notifications'
        ? 'No notifications.'
        : 'No scan activity yet.',
  );
}

Widget _refreshableList({
  required bool loading,
  required String? error,
  required List<Widget> items,
  required Future<void> Function() onRefresh,
  required String emptyMessage,
}) {
  if (loading) return const Center(child: CircularProgressIndicator());
  return RefreshIndicator(
    onRefresh: onRefresh,
    child: ListView(
      padding: const EdgeInsets.all(16),
      children: [
        if (error != null)
          Padding(
            padding: const EdgeInsets.only(bottom: 12),
            child: Text(error, style: const TextStyle(color: Colors.red)),
          ),
        if (items.isEmpty)
          Padding(
            padding: const EdgeInsets.symmetric(vertical: 50),
            child: Center(child: Text(emptyMessage)),
          )
        else
          ...items,
        const SizedBox(height: 24),
      ],
    ),
  );
}

Map<String, dynamic> _map(Object? value) =>
    value is Map<String, dynamic> ? value : <String, dynamic>{};

List<dynamic> _list(Object? value) =>
    value is List<dynamic> ? value : <dynamic>[];

String _initial(String? value) =>
    value == null || value.isEmpty ? '?' : value.substring(0, 1).toUpperCase();

Map<String, String> _safetyChecklist(Object? value) {
  final labels = <String, String>{};
  if (value is Map) {
    for (final entry in value.entries) {
      labels[entry.key.toString()] = entry.value.toString();
    }
  } else if (value is List) {
    for (final item in value) {
      final key = item.toString();
      labels[key] = switch (key) {
        'lab_coat' => 'Lab coat',
        'safety_goggles' => 'Safety goggles',
        _ => key.replaceAll('_', ' '),
      };
    }
  }
  return labels;
}
