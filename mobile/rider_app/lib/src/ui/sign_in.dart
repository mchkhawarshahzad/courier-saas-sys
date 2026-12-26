import 'package:material_ui/material_ui.dart';

import '../core/api.dart';
import '../core/app_state.dart';
import '../core/picture.dart';
import 'parts.dart';
import 'scanner.dart';

/// First the company, once per phone; then email and password.
class SignInScreen extends StatelessWidget {
  const SignInScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final state = AppScope.of(context);
    return Scaffold(
      body: SafeArea(
        child: Align(
          alignment: Alignment.topCenter,
          child: SingleChildScrollView(
            padding: const EdgeInsets.all(20),
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 420),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  const Align(alignment: AlignmentDirectional.centerEnd, child: LanguageMenu()),
                  const SizedBox(height: 24),
                  if (state.signedOutBy != null) Notice(state.signedOutBy!),
                  if (state.company == null) const _CompanyForm() else const _PasswordForm(),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}

class LanguageMenu extends StatelessWidget {
  const LanguageMenu({super.key});

  static const Map<String, String> names = {'en': 'English', 'ar': 'العربية', 'ur': 'اردو'};

  @override
  Widget build(BuildContext context) {
    final state = AppScope.of(context);
    return PopupMenuButton<String>(
      tooltip: context.t('Language'),
      onSelected: state.setLocale,
      itemBuilder: (_) => [for (final e in names.entries) CheckedPopupMenuItem(value: e.key, checked: e.key == state.locale, child: Text(e.value))],
      child: Container(
        constraints: const BoxConstraints(minHeight: 48),
        padding: const EdgeInsets.symmetric(horizontal: 12),
        child: Row(
          mainAxisSize: MainAxisSize.min,
          children: [
            const Icon(Icons.language, size: 20),
            const SizedBox(width: 8),
            Text(names[state.locale]!, style: Theme.of(context).textTheme.bodyLarge),
          ],
        ),
      ),
    );
  }
}

class _CompanyForm extends StatefulWidget {
  const _CompanyForm();

  @override
  State<_CompanyForm> createState() => _CompanyFormState();
}

class _CompanyFormState extends State<_CompanyForm> {
  final _address = TextEditingController();
  String? _error;

  @override
  void dispose() {
    _address.dispose();
    super.dispose();
  }

  Future<String?> _find(String text) async {
    try {
      await AppScope.read(context).choose(text);
      return null;
    } on ApiError catch (e) {
      if (mounted) setState(() => _error = e.message);
      return e.message;
    }
  }

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      Text(context.t('Which company do you ride for?'), style: const TextStyle(fontSize: 26, fontWeight: FontWeight.w700, height: 1.2)),
      const SizedBox(height: 8),
      Soft(context.t('Scan the code your branch shows you, or type the address of the company.')),
      const SizedBox(height: 24),
      FilledButton.icon(
        onPressed: () => Navigator.push(
          context,
          MaterialPageRoute<void>(
            builder: (_) => ScannerScreen(
              title: context.t('Scan the company code'),
              manual: false,
              onCode: (raw) async {
                final error = await _find(Uri.tryParse(raw)?.host ?? raw);
                return ScanReply(error ?? '', ok: error == null, finished: error == null);
              },
              raw: true,
            ),
          ),
        ),
        icon: const Icon(Icons.qr_code_scanner),
        label: Text(context.t('Scan the code')),
      ),
      const SizedBox(height: 20),
      TextField(
        controller: _address,
        keyboardType: TextInputType.url,
        autocorrect: false,
        textDirection: TextDirection.ltr,
        textInputAction: TextInputAction.go,
        decoration: InputDecoration(labelText: context.t('Address'), hintText: 'company.example.com', errorText: _error, errorMaxLines: 3),
        onSubmitted: _find,
      ),
      const SizedBox(height: 12),
      BusyButton(label: context.t('Continue'), outlined: true, onPressed: () => _find(_address.text)),
    ],
  );
}

class _PasswordForm extends StatefulWidget {
  const _PasswordForm();

  @override
  State<_PasswordForm> createState() => _PasswordFormState();
}

class _PasswordFormState extends State<_PasswordForm> {
  final _email = TextEditingController();
  final _password = TextEditingController();
  bool _shown = false;
  String? _error;

  @override
  void dispose() {
    _email.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _signIn() async {
    final state = AppScope.read(context);
    setState(() => _error = null);
    try {
      await state.signIn(plainDigits_(_email.text), _password.text);
    } on Offline {
      if (mounted) setState(() => _error = state.t('No connection. Signing in needs the internet.'));
    } on ApiError catch (e) {
      if (mounted) setState(() => _error = e.message.isEmpty ? state.t('The server had a problem. Try again in a moment.') : e.message);
    }
  }

  static String plainDigits_(String text) => text.trim();

  @override
  Widget build(BuildContext context) {
    final state = AppScope.of(context);
    final company = state.company!;
    return AutofillGroup(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          if (company.logo != null)
            Align(
              alignment: AlignmentDirectional.centerStart,
              child: Image.network(company.logo!, height: 48, errorBuilder: (_, _, _) => const SizedBox.shrink()),
            ),
          const SizedBox(height: 12),
          Text(company.name, style: const TextStyle(fontSize: 26, fontWeight: FontWeight.w700, height: 1.2)),
          Row(
            children: [
              Expanded(
                child: Ltr(state.address!.authority, style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant)),
              ),
              TextButton(onPressed: state.changeCompany, child: Text(context.t('Change'))),
            ],
          ),
          const SizedBox(height: 16),
          TextField(
            controller: _email,
            keyboardType: TextInputType.emailAddress,
            autofillHints: const [AutofillHints.username],
            autocorrect: false,
            textDirection: TextDirection.ltr,
            textInputAction: TextInputAction.next,
            decoration: InputDecoration(labelText: context.t('Email')),
          ),
          const SizedBox(height: 14),
          TextField(
            controller: _password,
            obscureText: !_shown,
            autofillHints: const [AutofillHints.password],
            textDirection: TextDirection.ltr,
            onSubmitted: (_) => _signIn(),
            decoration: InputDecoration(
              labelText: context.t('Password'),
              suffixIcon: IconButton(
                tooltip: _shown ? context.t('Hide the password') : context.t('Show the password'),
                onPressed: () => setState(() => _shown = !_shown),
                icon: Icon(_shown ? Icons.visibility_off_outlined : Icons.visibility_outlined),
              ),
            ),
          ),
          const SizedBox(height: 14),
          if (_error != null)
            Semantics(
              liveRegion: true,
              child: Notice(_error!, tone: Tone.bad, icon: Icons.error_outline),
            ),
          BusyButton(label: context.t('Sign in'), onPressed: _signIn),
          const SizedBox(height: 4),
          TextButton(onPressed: () => openWeb(context, company.forgotPassword), child: Text(context.t('Forgot your password?'))),
        ],
      ),
    );
  }
}

/// Kept here so the scanner of the sign-in page and the one of parcels read codes the same way.
String readCode(String raw, {required bool asIs}) => asIs ? raw.trim() : scannedCode(raw);
