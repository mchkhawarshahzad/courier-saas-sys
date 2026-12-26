import 'dart:async';
import 'dart:io';

import 'package:connectivity_plus/connectivity_plus.dart';
import 'package:device_info_plus/device_info_plus.dart';
import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:geolocator/geolocator.dart';

typedef Place = ({double latitude, double longitude, double accuracy, DateTime at});

/// What the app needs from the phone. Tests put their own in its place.
abstract class Device {
  Future<String?> secret(String name);
  Future<void> keepSecret(String name, String? value);
  Future<String> phoneName();
  String get platform;

  /// Asks for the permission when needed. Null when the rider or the phone does not allow it.
  Future<Place?> here();

  /// Whether the location can be used now, without asking.
  Future<bool> mayLocate();
  Stream<Place> way({required String title, required String text});
  Stream<void> get connected;

  /// Null when this build has no Firebase project, or the rider does not want messages.
  Future<String?> pushToken();
  Stream<void> get pushed;
}

class PhoneDevice implements Device {
  static const FlutterSecureStorage _keystore = FlutterSecureStorage(iOptions: IOSOptions(accessibility: KeychainAccessibility.first_unlock_this_device));

  // Set with --dart-define when the app is built. See the README.
  static const String _project = String.fromEnvironment('FIREBASE_PROJECT_ID');
  static const String _sender = String.fromEnvironment('FIREBASE_SENDER_ID');
  static const String _appId = String.fromEnvironment('FIREBASE_APP_ID');
  static const String _apiKey = String.fromEnvironment('FIREBASE_API_KEY');

  static bool get hasPush => _project.isNotEmpty && _sender.isNotEmpty && _appId.isNotEmpty && _apiKey.isNotEmpty;

  static Future<void> start() async {
    if (hasPush) {
      await Firebase.initializeApp(
        options: const FirebaseOptions(apiKey: _apiKey, appId: _appId, messagingSenderId: _sender, projectId: _project),
      );
    }
  }

  Place? _last;

  @override
  Future<String?> secret(String name) => _keystore.read(key: name);

  @override
  Future<void> keepSecret(String name, String? value) => value == null ? _keystore.delete(key: name) : _keystore.write(key: name, value: value);

  @override
  String get platform => Platform.isIOS ? 'ios' : 'android';

  @override
  Future<String> phoneName() async {
    final info = DeviceInfoPlugin();
    if (Platform.isIOS) return (await info.iosInfo).utsname.machine;
    final a = await info.androidInfo;
    return a.model.toLowerCase().startsWith(a.manufacturer.toLowerCase()) ? a.model : '${a.manufacturer} ${a.model}';
  }

  Future<bool> _allowed() async {
    if (!await Geolocator.isLocationServiceEnabled()) return false;
    var permission = await Geolocator.checkPermission();
    if (permission == LocationPermission.denied) permission = await Geolocator.requestPermission();
    return permission == LocationPermission.always || permission == LocationPermission.whileInUse;
  }

  @override
  Future<bool> mayLocate() async {
    final permission = await Geolocator.checkPermission();
    return (permission == LocationPermission.always || permission == LocationPermission.whileInUse) && await Geolocator.isLocationServiceEnabled();
  }

  static Place _place(Position p) => (latitude: p.latitude, longitude: p.longitude, accuracy: p.accuracy, at: p.timestamp);

  @override
  Future<Place?> here() async {
    final last = _last;
    if (last != null && DateTime.now().difference(last.at).inSeconds.abs() < 45 && last.accuracy < 60) return last;
    try {
      if (!await _allowed()) return null;
      return _last = _place(
        await Geolocator.getCurrentPosition(
          locationSettings: const LocationSettings(accuracy: LocationAccuracy.high, timeLimit: Duration(seconds: 10)),
        ),
      );
    } on Exception catch (e) {
      debugPrint('No position: $e');
      return null;
    }
  }

  @override
  Stream<Place> way({required String title, required String text}) async* {
    if (!await _allowed()) return;
    final settings = Platform.isIOS
        ? AppleSettings(accuracy: LocationAccuracy.high, distanceFilter: 30, activityType: ActivityType.automotiveNavigation, showBackgroundLocationIndicator: true)
        // The notification is how Android lets a rider see that the location is in use while the app is in the background.
        : AndroidSettings(
            accuracy: LocationAccuracy.high,
            distanceFilter: 30,
            intervalDuration: const Duration(seconds: 30),
            foregroundNotificationConfig: ForegroundNotificationConfig(notificationTitle: title, notificationText: text, setOngoing: true),
          );
    yield* Geolocator.getPositionStream(locationSettings: settings).map((p) => _last = _place(p));
  }

  @override
  Stream<void> get connected => Connectivity().onConnectivityChanged.where((all) => all.any((c) => c != ConnectivityResult.none));

  @override
  Future<String?> pushToken() async {
    if (!hasPush) return null;
    try {
      final asked = await FirebaseMessaging.instance.requestPermission();
      if (asked.authorizationStatus == AuthorizationStatus.denied) return null;
      // The server sends to tokens. "register" gives an installation id instead and switches tokens off.
      // ignore: deprecated_member_use
      return await FirebaseMessaging.instance.getToken();
    } on Exception catch (e) {
      debugPrint('No push: $e');
      return null;
    }
  }

  @override
  Stream<void> get pushed => hasPush ? MessageStreams.merge([FirebaseMessaging.onMessage, FirebaseMessaging.onMessageOpenedApp]) : const Stream.empty();
}

/// Both streams of messages in one; the content does not matter.
abstract final class MessageStreams {
  static Stream<void> merge(List<Stream<Object?>> streams) {
    late final StreamController<void> out;
    final subscriptions = <StreamSubscription<Object?>>[];
    out = StreamController<void>(
      onListen: () => subscriptions.addAll([for (final s in streams) s.listen((_) => out.add(null))]),
      onCancel: () async => Future.wait([for (final s in subscriptions) s.cancel()]),
    );
    return out.stream;
  }
}
