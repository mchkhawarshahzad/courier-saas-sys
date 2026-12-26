import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:rider_app/src/core/api.dart';
import 'package:rider_app/src/core/app_state.dart';
import 'package:rider_app/src/core/money.dart';
import 'package:rider_app/src/core/picture.dart';
import 'package:rider_app/src/core/store.dart';
import 'package:rider_app/src/core/sync.dart';

import 'support.dart';
import 'work.dart';

QueuedAction act(int id, String kind, Map<String, dynamic> data, {String state = 'queued'}) =>
    QueuedAction(id: id, uuid: 'u$id', kind: kind, at: DateTime.utc(2026, 6, 15, 8), data: data, state: state);

void main() {
  group('money', () {
    test('is exact, and written like on the web pages', () {
      expect((Money.of('0.1', 'PKR') + Money.of('0.2', 'PKR')).amount, '0.3000');
      expect(Money.of('1234567.891', 'PKR').format(), 'PKR 1,234,567.89');
      expect(Money.of('-1500', 'PKR').format(), 'PKR -1,500.00');
      expect(Money.of('1500', 'JPY', 0).format(), 'JPY 1,500');
      expect(Money.of('1.5', 'KWD', 3).format(), 'KWD 1.500');
      expect(Money.of('0.05', 'PKR').format(), 'PKR 0.05');
    });

    test('reads what people type on Arabic and Urdu keyboards', () {
      expect(Money.of('١٬٥٠٠٫٥', 'PKR').amount, '1500.5000');
      expect(Money.of('۱۵۰۰', 'PKR').amount, '1500.0000');
      expect(Money.tryOf('12.x', 'PKR', 2), isNull);
      expect(Money.tryOf('', 'PKR', 2), isNull);
      expect(Money.tryOf('1.23456', 'PKR', 2), isNull);
    });
  });

  test('an address is https, and a test server only where it is allowed', () {
    expect('${Api.address(' Alpha.Example.com/rider ')}', 'https://alpha.example.com');
    expect('${Api.address('https://alpha.example.com:8443/x')}', 'https://alpha.example.com:8443');
    expect(Api.address('http://alpha.example.com'), isNull);
    expect(Api.address('http://alpha.localhost:8000'), isNull);
    expect('${Api.address('alpha.localhost:8000', insecure: true)}', 'http://alpha.localhost:8000');
    expect(Api.address('http://alpha.example.com', insecure: true), isNull);
    expect(Api.address('hello'), isNull);
    expect(Api.address('a b.com'), isNull);
    expect(Api.address(''), isNull);
  });

  test('labels hold the number itself or the address of the tracking page', () {
    expect(scannedCode(' alp100-1 '), 'ALP100-1');
    expect(scannedCode('https://alpha.example.com/track?n=ALP100-1'), 'ALP100-1');
    expect(scannedCode('ALP۱۰۰'), 'ALP100');
  });

  group('the work on the phone', () {
    test('shows deliveries at once, and playing them twice changes nothing', () {
      final deliver = act(1, 'stop.deliver', {'stop': 'S1', 'recipient': 'Rafiq', 'collected': '1500'});
      final work = Work.from(day(), [
        deliver,
        act(2, 'stop.deliver', {'stop': 'S1', 'recipient': 'Rafiq', 'collected': '1500'}),
      ]);
      final s = work.stop('S1')!;
      expect(
        [s.status, s.allMine, s.due, work.pending],
        [
          'done',
          false,
          null,
          {'S1'},
        ],
      );
      expect(work.held.single.total.format(), 'PKR 1,750.00');
      expect(work.held.single.items.last['id'], isNull);
      expect(day()['runs'][0]['stops'][0]['status'], 'loaded');
    });

    test('keeps what was left when only some pieces are taken', () {
      final work = Work.from(day(), [
        act(1, 'stop.deliver', {
          'stop': 'S2',
          'recipient': 'Sana',
          'collected': '100',
          'pieces': ['ALP200-1'],
        }),
      ]);
      expect(work.stop('S2')!.result!['outcome'], 'part');
      expect(work.run('RUN1')!.carried, ['ALP200-2']);
    });

    test('a parcel is loaded when all of its pieces are', () {
      final one = Work.from(day(), [
        act(1, 'run.load', {'run': 'RUN2', 'code': 'ALP500-1'}),
      ]);
      expect(one.run('RUN2')!.toLoad, hasLength(1));
      final both = Work.from(day(), [
        act(1, 'run.load', {'run': 'RUN2', 'code': 'ALP500-1'}),
        act(2, 'run.load', {'run': 'RUN2', 'code': 'ALP500-2'}),
      ]);
      expect(both.run('RUN2')!.toLoad, isEmpty);
    });

    test('pickups, failures, shift and breaks', () {
      final work = Work.from(day(), [
        act(1, 'stop.collect', {'stop': 'S3', 'code': 'ALP300'}),
        act(2, 'stop.collect_unbooked', {'stop': 'S4', 'parcels': 3}),
        act(3, 'stop.collect', {'stop': 'S4', 'code': 'ALP777-1'}),
        act(4, 'stop.fail', {'stop': 'S1', 'reason': 'unavailable'}),
        act(5, 'break.start', {}),
      ]);
      expect(
        [
          for (final id in ['S3', 'S4', 'S1']) work.stop(id)!.status,
        ],
        ['done', 'done', 'failed'],
      );
      expect(work.stop('S1')!.result!['reason'], 'Nobody there');
      expect(work.onBreak, isTrue);
      expect(Work.from(day(), [act(1, 'duty.out', {})]).onDuty, isFalse);
    });

    test('a refused action is not shown as done', () {
      expect(
        Work.from(day(), [
          act(1, 'stop.deliver', {'stop': 'S1', 'recipient': 'x', 'collected': '1500'}, state: 'refused'),
        ]).stop('S1')!.isOpen,
        isTrue,
      );
    });
  });

  group('sending', () {
    late Directory folder;
    late Store store;
    late List<http.Request> requests;
    late Map<String, String> verdict;
    var broken = false;

    setUp(() async {
      folder = await Directory.systemTemp.createTemp('rider');
      store = await openStore(folder);
      (requests, verdict, broken) = ([], {}, false);
    });
    tearDown(() async {
      await store.close();
      await folder.delete(recursive: true);
    });

    Sync connect() {
      final client = MockClient((request) async {
        requests.add(request);
        const json = {'content-type': 'application/json'};
        if (broken) return http.Response('<h1>502</h1>', 502, headers: {'content-type': 'text/html'});
        if (request.url.path.endsWith('/actions')) {
          final all = (jsonDecode(request.body)['actions'] as List).cast<Map<String, dynamic>>();
          if (verdict['photo'] == 'lost') {
            return http.Response(
              jsonEncode({
                'results': [
                  for (final a in all) {'uuid': a['uuid'], 'status': a['data']['photo'] == null ? 'done' : 'missing', 'message': null},
                ],
              }),
              200,
              headers: json,
            );
          }
          return http.Response(
            jsonEncode({
              'results': [
                for (final a in all) {'uuid': a['uuid'], 'status': verdict[a['kind']] ?? 'done', 'message': verdict[a['kind']] == null ? null : 'No.'},
              ],
            }),
            200,
            headers: json,
          );
        }
        if (request.url.path.endsWith('/work')) return http.Response(jsonEncode(day()), 200, headers: {...json, 'etag': 'e1'});
        return http.Response('', 204);
      });
      return Sync(store, Api(client, Uri.parse('https://a.example.com'), version: '1'), 'a', onChange: () async {});
    }

    List<int> batches() => [
      for (final r in requests)
        if (r.url.path.endsWith('/actions')) (jsonDecode(r.body)['actions'] as List).length,
    ];

    test('goes in order and in small batches', () async {
      final sync = connect();
      for (var i = 0; i < 45; i++) {
        await store.add('a', 'u$i', 'run.load', DateTime.now(), {'n': i}, const []);
      }
      await sync.sync();
      expect(batches(), [20, 20, 5]);
      expect(await store.actions('a'), isEmpty);
      await sync.close();
    });

    test('a mistake is told while the rider watches, and kept for the branch otherwise', () async {
      verdict['stop.fail'] = 'refused';
      final sync = connect();
      expect(await sync.perform('stop.fail', {}), isA<Refused>());
      expect(await store.actions('a'), isEmpty);
      await sync.perform('stop.fail', {}, watch: false);
      await sync.sync();
      expect(jsonDecode(requests.lastWhere((r) => r.url.path.endsWith('/actions')).body)['attended'], isFalse);
      await sync.close();
    });

    test('a broken server loses nothing, and what comes later stays behind it', () async {
      broken = true;
      final sync = connect();
      expect(await sync.perform('duty.in', {}), isA<Kept>());
      expect(await sync.perform('break.start', {}), isA<Kept>());
      expect(sync.trouble, Trouble.server);
      broken = false;
      await sync.sync();
      expect((jsonDecode(requests.firstWhere((r) => r.url.path.endsWith('/actions') && r.body.contains('break.start')).body)['actions'] as List).map((a) => a['kind']), [
        'duty.in',
        'break.start',
      ]);
      expect(sync.trouble, Trouble.none);
      await sync.close();
    });

    test('an action goes without its files only when they are really lost', () async {
      verdict['photo'] = 'lost';
      final photo = File('${folder.path}/p.jpg')..writeAsBytesSync(png);
      final sync = connect();
      expect(await sync.perform('stop.deliver', {'stop': 'S1'}, files: {'photo': photo.path}), isA<Recorded>());
      final sent = [
        for (final r in requests)
          if (r.url.path.endsWith('/actions')) (jsonDecode(r.body)['actions'][0]['data'] as Map).containsKey('photo'),
      ];
      expect(sent, [true, true, true, false]);
      expect(requests.where((r) => r.url.path.endsWith('/uploads')), hasLength(3));
      await sync.close();
    });

    test('two riders on one phone do not see each other, and unsent work outlives signing out', () async {
      await store.add('a', 'u1', 'duty.in', DateTime.now(), {}, const []);
      await store.savePicture('a', day(), 'e', upTo: 0);
      expect(await store.actions('b'), isEmpty);
      expect(await store.picture('b'), isNull);
      await store.clear('a');
      expect(await store.picture('a'), isNull);
      expect(await store.waiting('a'), 1);
    });

    test('what arrives after the screens are gone tells nobody and follows no position', () async {
      TestWidgetsFlutterBinding.ensureInitialized();
      final device = TestDevice()..secrets['token'] = 't';
      await store.remember('', 'address', 'https://a.example.com');
      await store.remember('', 'account', 'a');
      final offline = MockClient((_) async => throw const SocketException('No connection'));
      final state = AppState(store: store, device: device, client: offline, version: '1', poll: const Duration(hours: 1));
      await state.start();
      await store.savePicture('a', day(), 'e', upTo: 0);
      final late = state.sync!.onChange();
      state.dispose();
      await late;
      expect(device.following, isFalse);
    });

    test('a sign-in page of a public Wi-Fi is no answer', () async {
      final api = Api(
        MockClient((_) async => http.Response('<html>Welcome</html>', 200, headers: {'content-type': 'text/html'})),
        Uri.parse('https://a.example.com'),
        version: '1',
      );
      await expectLater(api.work(null), throwsA(isA<Offline>()));
    });
  });
}
