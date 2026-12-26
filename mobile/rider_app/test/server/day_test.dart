import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/io_client.dart';
import 'package:rider_app/src/core/api.dart';
import 'package:rider_app/src/core/picture.dart';
import 'package:rider_app/src/core/store.dart';
import 'package:rider_app/src/core/sync.dart';

import '../support.dart';

/// The phone in tests/Mobile/RiderAppSyncTest.php. That test starts the server and this program, once for each part of
/// the day, so the phone is also switched off and on in between. Without a server there is nothing to check here.
void main() {
  final part = Platform.environment['PHONE_PART'];
  if (part == null) return;
  final folder = Directory(Platform.environment['PHONE_DIR']!);
  final port = int.parse(Platform.environment['PHONE_PORT']!);
  final memory = File('${folder.path}/memory.json');
  final data = part == 'morning' ? jsonDecode(Platform.environment['PHONE_DATA']!) as Map<String, dynamic> : jsonDecode(memory.readAsStringSync()) as Map<String, dynamic>;
  final numbers = (data['numbers'] as Map).cast<String, String>();

  // The address of the company, which only this test server knows.
  final web = WeakConnection(IOClient(HttpClient()..connectionFactory = (uri, _, _) => Socket.startConnect(InternetAddress.loopbackIPv4, port)));
  final base = Uri.parse('http://${data['host']}');
  late Store store;
  late Api api;
  late Sync sync;
  const account = 'alpha/rider';

  setUp(() async {
    store = await openStore(folder);
    api = Api(web, base, version: '1.0.0', token: data['token'] as String?);
  });
  tearDown(() async {
    await sync.close();
    await store.close();
  });

  void when(String name, String title, Future<void> Function() body) {
    if (part == name) test(title, body);
  }

  void connect([DateTime Function()? now]) => sync = Sync(store, api, account, onChange: () async {}, now: now ?? DateTime.now);
  Future<Work> work() async => Work.from((await store.picture(account))!, await store.actions(account));
  Stop stop(Work w, String name) => w.runs.expand((r) => r.stops).firstWhere((s) => s.number == numbers[name]);

  when('morning', 'morning: signs in, loads the work, then has no connection all day', () async {
    expect((await api.company()).name, 'Alpha Couriers');
    final session = await api.signIn(
      email: data['email'] as String,
      password: data['password'] as String,
      installation: '0f8b7a52-3f3e-4a53-9e4e-2f3f2f7f1a11',
      phone: 'Test phone',
      platform: 'android',
    );
    api.token = session.token;
    memory.writeAsStringSync(jsonEncode({...data, 'token': session.token}));

    var minutesAgo = 180;
    connect(() => DateTime.now().subtract(Duration(minutes: minutesAgo)));
    await sync.sync();
    expect(sync.trouble, Trouble.none);
    final first = await work();
    expect(first.runs.single.stops, hasLength(5));
    web.down = true;

    final image = File('${folder.path}/image.png')..writeAsBytesSync(png);
    final run = data['run'] as String;
    const place = {'latitude': 31.5204, 'longitude': 74.3587};
    Future<void> act(int ago, String kind, Map<String, dynamic> values, [Map<String, String> files = const {}]) async {
      minutesAgo = ago;
      expect(await sync.perform(kind, {...values, ...place}, files: files), isA<Kept>());
    }

    final both = {'signature': image.path, 'photo': image.path};
    await act(180, 'duty.in', {});
    for (final name in ['paid', 'pieces', 'closed', 'gone']) {
      for (final p in stop(first, name).pieces) {
        await act(175, 'run.load', {'run': run, 'code': p['code']});
      }
    }
    expect((await work()).runs.single.toLoad, isEmpty);
    await act(170, 'run.start', {
      'run': run,
      'stops': [for (final s in first.runs.single.stops) s.id],
    });
    await act(120, 'stop.deliver', {'stop': stop(first, 'paid').id, 'recipient': 'Rafiq', 'relation': 'self', 'collected': '1500.0000'}, both);
    await act(100, 'stop.deliver', {'stop': stop(first, 'pieces').id, 'recipient': 'Sana', 'relation': 'family'}, both);
    await act(80, 'stop.fail', {'stop': stop(first, 'closed').id, 'reason': 'unavailable', 'note': 'Gate locked'});
    await act(60, 'stop.deliver', {'stop': stop(first, 'gone').id, 'recipient': 'Omar', 'relation': 'self', 'collected': '300.0000'}, both);
    await act(40, 'stop.collect', {'stop': stop(first, 'pickup').id, 'code': stop(first, 'pickup').pieces.first['code']});
    await store.addPoint(account, DateTime.now().subtract(const Duration(minutes: 110)), 31.52, 74.35, 9);
    await store.addPoint(account, DateTime.now().subtract(const Duration(minutes: 50)), 31.53, 74.36, 9);

    // The rider sees the day as it was, although nothing has been sent.
    final now = await work();
    expect(
      [
        for (final name in ['paid', 'pieces', 'closed', 'gone', 'pickup']) stop(now, name).status,
      ],
      ['done', 'done', 'failed', 'done', 'done'],
    );
    expect(now.pending, hasLength(5));
    expect(now.held.single.total.format(), 'PKR 1,800.00');
    expect(sync.trouble, Trouble.offline);
    expect(await store.waiting(account), 12);
    // Kept for the evening, to send all of it a second time.
    memory.writeAsStringSync(
      jsonEncode({
        ...data,
        'token': session.token,
        'sent': [for (final a in await store.actions(account)) a.toJson()],
      }),
    );
  });

  when('evening', 'evening: everything arrives, although answers get lost', () async {
    connect();
    expect(await store.waiting(account), 12);
    // The server does the work, but the phone does not hear about it: at every file, at the actions, at the positions and at the work.
    web.loseEachOnce = true;
    var tries = 0;
    do {
      await sync.sync();
      expect(++tries, lessThan(30));
    } while (sync.trouble != Trouble.none);
    web.loseEachOnce = false;
    expect(tries, 10); // six files, the actions, the positions and the work, and then all is well
    expect(web.requests.where((r) => r == 'POST /actions').length, greaterThanOrEqualTo(2));
    expect(await store.actions(account), isEmpty);
    expect(await store.points(account), isEmpty);
    expect(store.folder.listSync(), isEmpty);

    final now = await work();
    expect(
      [
        for (final name in ['paid', 'pieces', 'closed', 'pickup']) stop(now, name).status,
      ],
      ['done', 'done', 'failed', 'done'],
    );
    expect(now.runs.single.stops.where((s) => s.number == numbers['gone']), isEmpty);
    expect(now.held.single.total.format(), 'PKR 1,500.00');
    expect(now.notices.where((n) => n['status'] == 'refused'), hasLength(2));

    // The same day once more, as a phone does that lost its memory of the answers.
    final again = await api.actions((data['sent'] as List).cast<Map<String, dynamic>>(), attended: false);
    expect(again.where((r) => r.status == 'done'), hasLength(10));
    expect(again.where((r) => r.status == 'refused'), hasLength(2));

    // A mistake while the rider watches comes back at once and is not stored anywhere.
    final wrong = await sync.perform('stop.fail', {'stop': stop(now, 'paid').id, 'reason': 'refused'});
    expect(wrong, isA<Refused>());
    expect((wrong as Refused).message, isNotEmpty);
    expect(await store.actions(account), isEmpty);

    // Handed in, the answer is lost, and the rider tries again.
    final ids = [for (final i in now.held.single.items) i['id'] as String];
    const operation = '6a1c1d3e-5a0c-4a77-8f0b-1b9f4be0d001';
    web.loseAnswers = 1;
    await expectLater(api.handIn(operation, 'PKR', ids), throwsA(isA<Offline>()));
    expect(await api.handIn(operation, 'PKR', ids), contains('1,500.00'));
    await sync.sync();
    expect((await work()).held, isEmpty);

    // Results and their files are there to look up.
    final history = await api.history();
    expect(history.items, hasLength(4));
    final signed = history.items.firstWhere((i) => i['signature'] == true);
    expect((await web.get(api.proof(signed['id'] as int, 'signature'), headers: api.headers)).headers['content-type'], 'image/png');
    expect((await api.history(query: numbers['paid']!)).items, hasLength(1));

    // Nothing has changed: the server says so without sending the work.
    expect(await api.work(await store.fact(account, 'etag')), isNull);
  });

  when('night', 'night: the rider reads what the branch says about the refused delivery', () async {
    connect();
    await sync.sync();
    final notices = (await work()).notices;
    expect([for (final n in notices) n['status']], ['settled', 'settled']);
    expect(notices.first['answer'], 'Bring it back to the branch.');
  });

  when('signed-out', 'signed out by staff: the phone notices, and keeps what waits', () async {
    connect();
    await sync.perform('duty.out', {}, watch: false);
    await sync.sync();
    expect(sync.trouble, Trouble.signedOut);
    expect(await store.waiting(account), 1);
    await store.clear(account);
    expect(await store.picture(account), isNull);
    expect(await store.waiting(account), 1);
  });
}
