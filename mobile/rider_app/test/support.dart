import 'dart:async';
import 'dart:io';

import 'package:http/http.dart' as http;
import 'package:rider_app/src/core/device.dart';
import 'package:rider_app/src/core/store.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

Future<Store> openStore(Directory folder) {
  sqfliteFfiInit();
  return Store.open(databaseFactoryFfiNoIsolate, '${folder.path}/rider.db', Directory('${folder.path}/waiting'));
}

/// The smallest PNG there is.
const List<int> png = [
  137, 80, 78, 71, 13, 10, 26, 10, 0, 0, 0, 13, 73, 72, 68, 82, 0, 0, 0, 1, 0, 0, 0, 1, 8, 6, 0, 0, 0, 31, 21, 196, 137, 0, 0, 0, 13, 73, 68, 65, 84, //
  120, 156, 99, 248, 207, 192, 240, 31, 0, 5, 0, 1, 255, 137, 153, 61, 29, 0, 0, 0, 0, 73, 69, 78, 68, 174, 66, 96, 130,
];

/// A connection that can be gone, or that loses answers after the server has done its work.
class WeakConnection extends http.BaseClient {
  WeakConnection(this.inner);
  final http.Client inner;
  bool down = false;

  /// How many answers get lost from now on.
  int loseAnswers = 0;

  /// The first answer to every file and every other address gets lost.
  bool loseEachOnce = false;
  final Set<String> _lost = {};
  final List<String> requests = [];

  @override
  Future<http.StreamedResponse> send(http.BaseRequest request) async {
    if (down) throw const SocketException('No connection');
    requests.add('${request.method} ${request.url.path.split('/v1').last}');
    final response = await inner.send(request);
    final once = loseEachOnce && _lost.add('${request.url.path}${request is http.MultipartRequest ? request.fields['uuid'] : ''}');
    if (loseAnswers > 0 || once) {
      if (!once) loseAnswers--;
      await response.stream.drain<void>();
      throw http.ClientException('Connection closed before the answer was complete');
    }
    return response;
  }
}

class TestDevice implements Device {
  final Map<String, String> secrets = {};
  Place? place = (latitude: 31.5204, longitude: 74.3587, accuracy: 8, at: DateTime(2026, 6, 15, 12));
  final connection = StreamController<void>.broadcast();
  final positions = StreamController<Place>.broadcast();
  bool following = false;

  @override
  Future<String?> secret(String name) async => secrets[name];
  @override
  Future<void> keepSecret(String name, String? value) async => value == null ? secrets.remove(name) : secrets[name] = value;
  @override
  Future<String> phoneName() async => 'Test phone';
  @override
  String get platform => 'android';
  @override
  Future<Place?> here() async => place;
  @override
  Future<bool> mayLocate() async => place != null;
  @override
  Stream<Place> way({required String title, required String text}) => place == null
      ? const Stream.empty()
      : Stream.multi((c) {
          following = true;
          final s = positions.stream.listen(c.add);
          c.onCancel = () {
            following = false;
            return s.cancel();
          };
        });
  @override
  Stream<void> get connected => connection.stream;
  @override
  Future<String?> pushToken() async => null;
  @override
  Stream<void> get pushed => const Stream.empty();
}
