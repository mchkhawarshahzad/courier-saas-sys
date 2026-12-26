import 'dart:async';
import 'dart:convert';

import 'package:flutter/widgets.dart';
import 'package:http/http.dart' as http;
import 'package:uuid/uuid.dart';

import '../l10n/texts.dart';
import 'api.dart';
import 'device.dart';
import 'picture.dart';
import 'store.dart';
import 'sync.dart';

/// The one object behind all screens.
class AppState extends ChangeNotifier with WidgetsBindingObserver {
  AppState({required this.store, required this.device, required this.client, required this.version, this.insecure = false, this.poll = const Duration(seconds: 60)});

  final Store store;
  final Device device;
  final http.Client client;
  final String version;

  /// A test server without a certificate is allowed. Never in a release.
  final bool insecure;
  final Duration poll;

  static const List<String> languages = ['en', 'ar', 'ur'];

  bool ready = false;
  String? _locale;
  Uri? address;
  Company? company;
  String? account;
  Api? api;
  Sync? sync;
  Work? work;
  List<QueuedAction> actions = const [];
  final List<StreamSubscription<Object?>> _streams = [];
  StreamSubscription<Place>? _way;
  Timer? _timer;

  String get locale => _locale ?? _phoneLocale();
  bool get signedIn => account != null;
  int get waiting => actions.where((a) => a.state == 'queued').length;
  Trouble get trouble => sync?.trouble ?? Trouble.none;
  bool get offline => trouble == Trouble.offline;

  static String _phoneLocale() {
    final code = WidgetsBinding.instance.platformDispatcher.locale.languageCode;
    return languages.contains(code) ? code : 'en';
  }

  String t(String text, [Map<String, Object> values = const {}]) => translate(locale, text, values);

  Future<void> start() async {
    WidgetsBinding.instance.addObserver(this);
    _locale = await store.fact('', 'locale');
    final saved = await store.fact('', 'address');
    if (saved != null) {
      address = Uri.parse(saved);
      final known = await store.fact('', 'company');
      if (known != null) company = _company(jsonDecode(known) as Map<String, dynamic>);
    }
    final account = await store.fact('', 'account');
    final token = await device.secret('token');
    if (account != null && account.isNotEmpty && token != null && address != null) {
      await _enter(account, token);
      unawaited(_tellServer());
    }
    _streams.addAll([device.connected.listen((_) => sync?.sync()), device.pushed.listen((_) => sync?.sync())]);
    ready = true;
    notifyListeners();
  }

  static Company _company(Map<String, dynamic> j) =>
      Company(name: j['name'] as String, color: j['color'] as String?, logo: j['logo'] as String?, forgotPassword: j['forgot'] as String);

  Future<void> setLocale(String code) async {
    _locale = code;
    api?.locale = code;
    await store.remember('', 'locale', code);
    notifyListeners();
    // The server's own texts, such as reasons, come in the new language too.
    if (account != null) await store.remember(account!, 'etag', '');
    unawaited(sync?.sync());
    unawaited(_tellServer());
  }

  /// Finds out whether a company answers at this address.
  Future<void> choose(String text) async {
    final uri = Api.address(text, insecure: insecure);
    if (uri == null) throw ApiError(0, t('This is not an address. It looks like "company.example.com".'));
    final Company found;
    try {
      found = await Api(client, uri, version: version, locale: locale).company();
    } on Offline {
      throw ApiError(0, t('No connection to this address. Check it, and your internet.'));
    } on ApiError catch (e) {
      throw ApiError(e.status, e.status == 404 || e.message.isEmpty ? t('No courier company uses this address.') : e.message);
    }
    address = uri;
    company = found;
    await store.remember('', 'address', '$uri');
    await store.remember('', 'company', jsonEncode({'name': found.name, 'color': found.color, 'logo': found.logo, 'forgot': found.forgotPassword}));
    notifyListeners();
  }

  void changeCompany() {
    company = null;
    notifyListeners();
  }

  Future<void> signIn(String email, String password) async {
    var installation = await store.fact('', 'installation');
    if (installation == null) await store.remember('', 'installation', installation = const Uuid().v4());
    final session = await Api(
      client,
      address!,
      version: version,
      locale: locale,
    ).signIn(email: email, password: password, installation: installation, phone: await device.phoneName(), platform: device.platform);
    final account = '${address!.authority}/${session.rider}';
    await device.keepSecret('token', session.token);
    await store.remember('', 'account', account);
    await _enter(account, session.token);
    notifyListeners();
    await sync!.sync();
    unawaited(_tellServer());
  }

  Future<void> _enter(String account, String token) async {
    this.account = account;
    api = Api(client, address!, version: version, token: token, locale: locale);
    sync = Sync(store, api!, account, onChange: _reload);
    await _reload();
    _setTimer();
    unawaited(sync!.sync());
  }

  /// Unsent actions stay on the phone and go out when the same rider signs in again.
  Future<void> signOut() async {
    final leaving = api;
    final account = this.account;
    await _leave();
    if (account != null) await store.clear(account);
    try {
      await leaving?.signOut();
    } on Offline {
      // The phone forgot its token already; staff can still sign it out in the panel.
    } on ApiError {
      // The same.
    }
  }

  Future<void> _leave() async {
    unawaited(sync?.close());
    _timer?.cancel();
    await _way?.cancel();
    _way = null;
    sync = null;
    api = null;
    account = null;
    work = null;
    actions = const [];
    await device.keepSecret('token', null);
    await store.remember('', 'account', '');
    notifyListeners();
  }

  Future<void> _tellServer() async {
    try {
      await api?.updateSession(pushToken: await device.pushToken());
    } on Offline {
      // Told at the next start.
    } on ApiError {
      // The same.
    }
  }

  Future<void> _reload() async {
    final account = this.account;
    if (account == null) return;
    final picture = await store.picture(account);
    final actions = await store.actions(account);
    if (_closed || this.account != account) return;
    this.actions = actions;
    work = picture == null ? null : Work.from(picture, actions);
    if (trouble == Trouble.signedOut) {
      // Signed out by staff, or a new password. What waits stays for the next sign-in.
      await _leave();
      signedOutBy = t('You were signed out. Please sign in again.');
      notifyListeners();
      return;
    }
    signedOutBy = null;
    _follow();
    notifyListeners();
  }

  String? signedOutBy;

  /// On shift, but the phone gives no position. The rider is told, because the branch then sees nothing.
  bool locationOff = false;

  /// Records the way during the shift, and nothing outside of it or in a break.
  void _follow() {
    final wanted = work != null && work!.onDuty && !work!.onBreak;
    if (wanted == (_way != null)) return;
    if (!wanted) {
      unawaited(_way!.cancel());
      _way = null;
      locationOff = false;
      return;
    }
    final account = this.account!;
    _way = device
        .way(title: t('You are on shift'), text: t('Your branch sees where you are until the shift ends.'))
        .listen(
          (p) async {
            if (p.accuracy <= 200) await store.addPoint(account, p.at, p.latitude, p.longitude, p.accuracy);
          },
          onError: (Object e) => debugPrint('Location stopped: $e'),
          onDone: () {
            locationOff = true;
            notifyListeners();
          },
        );
  }

  void _setTimer() {
    _timer?.cancel();
    _timer = Timer.periodic(poll, (_) => sync?.sync());
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state != AppLifecycleState.resumed) return;
    sync?.sync();
    if (locationOff) unawaited(_followAgain());
  }

  Future<void> _followAgain() async {
    if (!await device.mayLocate()) return;
    await _way?.cancel();
    if (_closed) return;
    _way = null;
    locationOff = false;
    _follow();
    notifyListeners();
  }

  /// Does something, with the place where it happened.
  Future<Outcome> perform(String kind, Map<String, dynamic> data, {Map<String, String> files = const {}, Place? place, bool watch = true}) => sync!.perform(
    kind,
    {
      ...data,
      if (place != null) ...{'latitude': place.latitude, 'longitude': place.longitude},
    },
    files: files,
    watch: watch,
  );

  /// Answers may still arrive after the screens are gone. They are kept, but nobody is told and no position is followed.
  bool _closed = false;

  @override
  void notifyListeners() {
    if (!_closed) super.notifyListeners();
  }

  @override
  void dispose() {
    _closed = true;
    WidgetsBinding.instance.removeObserver(this);
    unawaited(sync?.close());
    _timer?.cancel();
    _way?.cancel();
    for (final s in _streams) {
      s.cancel();
    }
    super.dispose();
  }
}

/// Gives the state to the screens below it and rebuilds them when it changes.
class AppScope extends InheritedNotifier<AppState> {
  const AppScope({required AppState state, required super.child, super.key}) : super(notifier: state);

  static AppState of(BuildContext context) => context.dependOnInheritedWidgetOfExactType<AppScope>()!.notifier!;
  static AppState read(BuildContext context) => context.getInheritedWidgetOfExactType<AppScope>()!.notifier!;
}

extension Texts on BuildContext {
  String t(String text, [Map<String, Object> values = const {}]) => AppScope.of(this).t(text, values);
}
