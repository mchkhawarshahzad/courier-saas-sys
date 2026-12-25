import 'dart:convert';
import 'dart:io';
import 'dart:ui' as ui;

import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:intl/date_symbol_data_local.dart';
import 'package:material_ui/material_ui.dart';
import 'package:rider_app/src/app.dart';
import 'package:rider_app/src/core/app_state.dart';
import 'package:rider_app/src/core/store.dart';
import 'package:rider_app/src/ui/signature.dart';

import 'support.dart';
import 'work.dart';

/// Answers like the server, and remembers what it was sent.
class Server {
  Map<String, dynamic> work = day();
  final List<Map<String, dynamic>> actions = [];
  final List<String> uploads = [];
  String? refuse;
  int signIns = 0;

  Future<http.Response> answer(http.Request request) async {
    http.Response json(Object body, [int status = 200]) => http.Response.bytes(utf8.encode(jsonEncode(body)), status, headers: {'content-type': 'application/json'});
    final path = request.url.path.split('/v1').last;
    switch ('${request.method} $path') {
      case 'GET /company':
        return request.url.host == 'alpha.example.com'
            ? json({'name': 'Alpha Couriers', 'logo': null, 'color': '#7A1F3D', 'forgot_password': 'https://alpha.example.com/rider/forgot-password'})
            : http.Response('<h1>404</h1>', 404, headers: {'content-type': 'text/html'});
      case 'POST /session':
        signIns++;
        return jsonDecode(request.body)['password'] == 'right'
            ? json({
                'token': 'T',
                'rider': {'id': '01R', 'name': 'Bilal Rider'},
              }, 201)
            : json({
                'message': 'x',
                'errors': {
                  'email': ['These details are not right.'],
                },
              }, 422);
      case 'GET /work':
        return json(work);
      case 'POST /actions':
        final all = (jsonDecode(request.body)['actions'] as List).cast<Map<String, dynamic>>();
        actions.addAll(all);
        return json({
          'results': [
            for (final a in all) {'uuid': a['uuid'], 'status': refuse == null ? 'done' : 'refused', 'message': refuse},
          ],
        });
      case 'GET /history':
        return json({
          'more': false,
          'items': [
            {
              'id': 9,
              'at': '2026-06-14T10:00:00+00:00',
              'kind': 'delivery',
              'outcome': 'delivered',
              'number': 'ALP090',
              'name': 'Sana Malik',
              'lines': ['12 Mall Road'],
              'reason': null,
              'note': null,
              'parcels': null,
              'recipient': 'Sana',
              'collected': 'PKR 250.00',
              'signature': false,
              'photo': false,
            },
          ],
        });
      case 'POST /cash':
        return json({'message': 'Handed in: PKR 250.00. The branch counts it now.', 'number': 'CT-2'});
    }
    if (path == '/uploads') uploads.add(path);
    return http.Response('', 204);
  }
}

void main() {
  late Directory folder;
  late Store store;
  late Server server;
  late WeakConnection web;
  late TestDevice device;
  late AppState state;

  setUpAll(() async {
    await initializeDateFormatting();
    // The fonts of a phone, so that widths are real. FONTS names a folder with a Roboto that has Arabic letters, only for pictures.
    Future<void> font(String family, List<String> files) async {
      final loader = FontLoader(family);
      for (final f in files.map(File.new).where((f) => f.existsSync())) {
        loader.addFont(f.readAsBytes().then((b) => ByteData.sublistView(b)));
      }
      await loader.load();
    }

    final fonts = '${File(Platform.resolvedExecutable).parent.parent.parent.path}/material_fonts';
    await font('Roboto', [
      for (final w in ['Regular', 'Bold']) '${Platform.environment['FONTS'] ?? fonts}/Roboto-$w.ttf',
    ]);
    await font('MaterialIcons', ['$fonts/MaterialIcons-Regular.otf']);
  });

  setUp(() async {
    folder = await Directory.systemTemp.createTemp('rider');
    store = await openStore(folder);
    server = Server();
    web = WeakConnection(MockClient(server.answer));
    device = TestDevice();
    state = AppState(store: store, device: device, client: web, version: '1.0.0', poll: const Duration(hours: 1));
  });
  tearDown(() async {
    await store.close();
    await folder.delete(recursive: true);
  });

  Future<void> settle(WidgetTester tester) async {
    for (var i = 0; i < 6; i++) {
      await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 8)));
      await tester.pump(const Duration(milliseconds: 400));
    }
  }

  Future<void> open(
    WidgetTester tester, {
    bool signedIn = true,
    String locale = 'en',
    Brightness brightness = Brightness.light,
    double text = 1,
    Size size = const Size(390, 844),
  }) async {
    tester.view.physicalSize = size * 2;
    tester.view.devicePixelRatio = 2;
    tester.platformDispatcher.platformBrightnessTestValue = brightness;
    tester.platformDispatcher.textScaleFactorTestValue = text;
    addTearDown(tester.view.reset);
    addTearDown(tester.platformDispatcher.clearAllTestValues);
    await tester.runAsync(() async {
      await store.remember('', 'locale', locale);
      if (signedIn) {
        await store.remember('', 'address', 'https://alpha.example.com');
        await store.remember('', 'company', jsonEncode({'name': 'Alpha Couriers', 'color': null, 'logo': null, 'forgot': 'https://alpha.example.com/x'}));
        await store.remember('', 'account', 'alpha.example.com/01R');
        device.secrets['token'] = 'T';
      }
    });
    await tester.pumpWidget(RiderApp(state));
    await tester.runAsync(state.start);
    await settle(tester);
  }

  Future<void> close(WidgetTester tester) async {
    await tester.pumpWidget(const SizedBox());
    state.dispose();
    await tester.pump(const Duration(seconds: 6));
  }

  /// A phone whose camera the app may not use.
  void noCamera(WidgetTester tester) {
    const base = 'dev.steenbakker.mobile_scanner/scanner';
    final messenger = tester.binding.defaultBinaryMessenger;
    messenger.setMockMethodCallHandler(
      const MethodChannel('$base/method'),
      (call) async => switch (call.method) {
        'state' => 2,
        'request' => false,
        _ => null,
      },
    );
    for (final name in ['event', 'deviceOrientation']) {
      messenger.setMockStreamHandler(EventChannel('$base/$name'), MockStreamHandler.inline(onListen: (_, _) {}));
    }
  }

  String t(String text, [Map<String, Object> v = const {}]) => state.t(text, v);

  Future<void> tap(WidgetTester tester, Finder finder) async {
    // Lists build only what is near the screen.
    for (var i = 0; i < 12 && finder.evaluate().isEmpty; i++) {
      await tester.drag(find.byType(Scrollable).hitTestable().first, const Offset(0, -300));
      await tester.pump(const Duration(milliseconds: 300));
    }
    await tester.ensureVisible(finder.first);
    await tester.pump(const Duration(milliseconds: 300));
    await tester.tap(finder.first);
    await settle(tester);
  }

  Future<void> picture(WidgetTester tester, String name) async {
    final target = Platform.environment['PICTURES'];
    if (target == null) return;
    await tester.runAsync(() async {
      final image = await (tester.binding.renderViews.first.debugLayer! as OffsetLayer).toImage(Offset.zero & (tester.view.physicalSize), pixelRatio: 1);
      final data = await image.toByteData(format: ui.ImageByteFormat.png);
      File('$target/$name.png').writeAsBytesSync(data!.buffer.asUint8List());
    });
  }

  Future<void> check(WidgetTester tester) async {
    await expectLater(tester, meetsGuideline(androidTapTargetGuideline));
    await expectLater(tester, meetsGuideline(labeledTapTargetGuideline));
    // It measures the letters on the screen, and the test fonts have no Arabic ones. The colours are the same in every language.
    if (state.locale == 'en' || Platform.environment.containsKey('FONTS')) await expectLater(tester, meetsGuideline(textContrastGuideline));
  }

  for (final (locale, brightness, text, width) in [
    ('en', Brightness.light, 1.0, 390.0),
    ('en', Brightness.dark, 1.0, 390.0),
    ('ar', Brightness.dark, 1.0, 360.0),
    ('ur', Brightness.light, 1.3, 390.0),
    ('en', Brightness.light, 2.0, 320.0),
  ]) {
    testWidgets('every screen fits, is labelled and has contrast: $locale ${brightness.name} text x$text, $width wide', (tester) async {
      final handle = tester.ensureSemantics();
      server.work['notices'] = [
        {
          'uuid': 'n1',
          'kind': 'stop.deliver',
          'at': '2026-06-15T06:00:00+00:00',
          'status': 'refused',
          'message': 'This stop already has a result.',
          'answer': null,
          'about': 'ALP080',
        },
        {
          'uuid': 'n2',
          'kind': 'run.load',
          'at': '2026-06-14T06:00:00+00:00',
          'status': 'settled',
          'message': 'This parcel is not on this run.',
          'answer': 'Bring it back.',
          'about': 'ALP081',
        },
      ];
      await open(tester, locale: locale, brightness: brightness, text: text, size: Size(width, 844));
      final tag = '$locale-${brightness.name}-$text';
      Future<void> look(String name) async {
        expect(tester.takeException(), isNull, reason: name);
        await picture(tester, '$name-$tag');
        await check(tester);
      }

      Future<void> back() async {
        await tap(tester, find.byType(BackButton).last);
      }

      await look('today');
      await tap(tester, find.byTooltip(t('Messages')));
      await look('messages');
      await back();
      await tap(tester, find.text('RUN-0001'));
      await look('run');
      await tap(tester, find.text('Rafiq Ahmed'));
      await look('stop');
      await tap(tester, find.text(t('Hand over')));
      await look('deliver');
      await back();
      await tap(tester, find.text(t('Could not hand over')));
      await tap(tester, find.text('Wants another day'));
      await look('fail');
      await back();
      await back();
      await tap(tester, find.text('Gulberg Books'));
      await look('pickup');
      await tap(tester, find.text(t('Parcels without a label')));
      await look('count');
      await back();
      await back();
      await back();
      await tap(tester, find.text(t('Cash')));
      await look('cash');
      await tap(tester, find.text(t('History')));
      await look('history');
      await tap(tester, find.text('Sana Malik'));
      await look('entry');
      await back();
      await tap(tester, find.text(t('You')));
      await look('you');
      await close(tester);
      handle.dispose();
    });
  }

  testWidgets('signing in: a wrong address, a wrong password, then the work', (tester) async {
    await open(tester, signedIn: false);
    await picture(tester, 'company');
    await tester.enterText(find.byType(TextField), 'nothing');
    await tap(tester, find.text('Continue'));
    expect(find.textContaining('This is not an address'), findsOneWidget);
    await tester.enterText(find.byType(TextField), 'other.example.com');
    await tap(tester, find.text('Continue'));
    expect(find.text('No courier company uses this address.'), findsOneWidget);
    await tester.enterText(find.byType(TextField), 'alpha.example.com');
    await tap(tester, find.text('Continue'));
    expect(find.text('Alpha Couriers'), findsOneWidget);
    await picture(tester, 'password');
    await tester.enterText(find.byType(TextField).first, 'bilal@example.com');
    await tester.enterText(find.byType(TextField).last, 'wrong');
    await tap(tester, find.text('Sign in'));
    expect(find.text('These details are not right.'), findsOneWidget);
    await tester.enterText(find.byType(TextField).last, 'right');
    await tap(tester, find.text('Sign in'));
    expect(find.text('On shift'), findsOneWidget);
    expect(device.secrets['token'], 'T');
    expect(await tester.runAsync(() async => File('${folder.path}/rider.db').readAsBytes().then((b) => latin1.decode(b).contains('right'))), isFalse);
    await close(tester);
  });

  Future<void> sign(WidgetTester tester) async {
    FocusManager.instance.primaryFocus?.unfocus();
    await tester.pump(const Duration(seconds: 1));
    await tester.ensureVisible(find.byType(SignaturePad));
    await tester.pumpAndSettle();
    final at = tester.getCenter(find.byType(SignaturePad));
    final finger = await tester.startGesture(at - const Offset(80, 0));
    for (var i = 0; i < 16; i++) {
      await finger.moveBy(Offset(10, i.isEven ? 14 : -14));
    }
    await finger.up();
    await tester.pump();
  }

  testWidgets('a delivery asks for the money and the proofs, and is kept without a connection', (tester) async {
    server.work['rules']['proofs'] = ['signature', 'position'];
    await open(tester);
    web.down = true;
    await tap(tester, find.text('Rafiq Ahmed'));
    await tap(tester, find.text('Hand over'));
    await tap(tester, find.text('Save delivery'));
    expect(find.text('Enter the amount you were given.'), findsWidgets);
    expect(find.text('The receiver has to sign.'), findsOneWidget);
    await tester.enterText(find.byType(TextField).first, '1400');
    await tap(tester, find.text('Save delivery'));
    expect(find.textContaining('It has to be exactly'), findsWidgets);
    await tester.enterText(find.byType(TextField).first, '١٥٠٠');
    await sign(tester);
    await picture(tester, 'signed');
    await tap(tester, find.text('Save delivery'));
    await settle(tester);
    await picture(tester, 'after-save');
    expect(find.byType(SignaturePad), findsNothing);
    expect(server.actions, isEmpty);
    expect(state.waiting, 1);
    expect(state.work!.held.single.total.format(), 'PKR 1,750.00');
    await picture(tester, 'offline');

    web.down = false;
    device.connection.add(null);
    await settle(tester);
    expect(state.waiting, 0);
    expect(server.uploads, hasLength(1));
    final data = server.actions.single['data'] as Map;
    expect([data['stop'], data['recipient'], data['collected'], data['latitude']], ['S1', 'Rafiq Ahmed', '1500.0000', 31.5204]);
    await close(tester);
  });

  testWidgets('a refusal is shown on the form and nothing is stored', (tester) async {
    server.refuse = 'Your branch has taken this parcel off your run.';
    await open(tester);
    await tap(tester, find.text('Rafiq Ahmed'));
    await tap(tester, find.text('Could not hand over'));
    await tap(tester, find.text('Save'));
    expect(find.text('Choose a reason.'), findsOneWidget);
    await tap(tester, find.text('Nobody there'));
    await tap(tester, find.text('Save'));
    expect(find.text('Your branch has taken this parcel off your run.'), findsOneWidget);
    expect(state.actions, isEmpty);
    await tap(tester, find.text('OK'));
    expect(find.text('Nobody there'), findsOneWidget);
    await close(tester);
  });

  testWidgets('the way is recorded on shift, not in a break and not after it', (tester) async {
    await open(tester);
    expect(device.following, isTrue);
    device.positions.add((latitude: 31.5, longitude: 74.3, accuracy: 9, at: DateTime.now()));
    device.positions.add((latitude: 31.5, longitude: 74.3, accuracy: 900, at: DateTime.now()));
    await settle(tester);
    expect(await tester.runAsync(() => store.points('alpha.example.com/01R')), hasLength(1));
    server.work['duty']['state'] = 'break';
    await tap(tester, find.text('Take a break'));
    expect(device.following, isFalse);
    server.work['duty']['state'] = 'available';
    await tap(tester, find.text('End break'));
    expect(device.following, isTrue);
    server.work['duty']['state'] = 'off';
    await tap(tester, find.text('End shift'));
    expect(device.following, isFalse);
    expect(server.actions.map((a) => a['kind']), ['break.start', 'break.end', 'duty.out']);
    await close(tester);
  });

  testWidgets('without permission for the location the rider is told that nobody sees them', (tester) async {
    device.place = null;
    await open(tester);
    expect(find.textContaining('Your branch does not see where you are'), findsOneWidget);
    await close(tester);
  });

  testWidgets('cash is handed in only with a connection', (tester) async {
    await open(tester);
    await tap(tester, find.text('Cash'));
    await tap(tester, find.textContaining('Hand in'));
    await tap(tester, find.widgetWithText(FilledButton, 'Hand in'));
    expect(web.requests.where((r) => r == 'POST /cash'), hasLength(1));
    web.down = true;
    device.connection.add(null);
    await settle(tester);
    expect(find.text('Handing in needs a connection, after everything has been sent.'), findsOneWidget);
    await close(tester);
  });

  testWidgets('signing out removes the work from the phone and warns about what waits', (tester) async {
    await open(tester);
    web.down = true;
    await tap(tester, find.text('Take a break'));
    await tap(tester, find.text('You'));
    await tap(tester, find.text('Sign out'));
    expect(find.textContaining('Not sent yet: 1'), findsOneWidget);
    await tap(tester, find.widgetWithText(FilledButton, 'Sign out'));
    expect(find.text('Password'), findsOneWidget);
    expect(device.secrets, isEmpty);
    expect(await tester.runAsync(() => store.picture('alpha.example.com/01R')), isNull);
    expect(await tester.runAsync(() => store.waiting('alpha.example.com/01R')), 1);
    await close(tester);
  });

  testWidgets('loading: a wrong parcel is refused, the last piece closes the scanner, and the run starts', (tester) async {
    noCamera(tester);
    server.work['runs'] = [server.work['runs'][1]];
    await open(tester);
    web.down = true;
    device.connection.add(null);
    await settle(tester);
    await tap(tester, find.text('RUN-0002'));
    await tap(tester, find.text('Scan parcels'));
    Future<void> type(String code) async {
      await tester.enterText(find.byType(TextField), code);
      await tap(tester, find.text('Add'));
    }

    expect(find.textContaining('The app may not use the camera'), findsOneWidget);
    await type('XYZ');
    expect(find.text('This parcel is not on your run. Put it aside.'), findsOneWidget);
    await type('alp500-1');
    expect(find.textContaining('is on board. Still to scan: 1'), findsOneWidget);
    await picture(tester, 'scanner');
    await type('https://alpha.example.com/track?n=ALP500-2');
    expect(find.text('Start run'), findsOneWidget);
    expect(find.text('Load your parcels'), findsNothing);
    await tap(tester, find.text('Start run'));
    expect(state.work!.run('RUN2')!.started, isTrue);
    web.down = false;
    device.connection.add(null);
    await settle(tester);
    expect(server.actions.map((a) => a['kind']), ['run.load', 'run.load', 'run.start']);
    expect(server.actions.last['data']['stops'], ['S5']);
    await close(tester);
  });

  testWidgets('a run cannot be finished offline while parcels are on board', (tester) async {
    server.work['runs'][0]['stops'] = [server.work['runs'][0]['stops'][0]];
    await open(tester);
    web.down = true;
    await tap(tester, find.text('Rafiq Ahmed'));
    await tap(tester, find.text('Could not hand over'));
    await tap(tester, find.text('Nobody there'));
    await tap(tester, find.text('Save'));
    await tap(tester, find.text('RUN-0001'));
    await tap(tester, find.text('Finish run'));
    expect(find.text('You still have parcels'), findsOneWidget);
    expect(find.textContaining('ALP100-1'), findsOneWidget);
    await close(tester);
  });

  testWidgets('the map shows the stops in their order', (tester) async {
    // Where the map keeps its pictures.
    tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(const MethodChannel('plugins.flutter.io/path_provider'), (_) async => folder.path);
    server.work['company']['map_tiles'] = 'https://tiles.example.com/{z}/{x}/{y}.png';
    server.work['runs'][0]['stops'][1]['position'] = [31.52, 74.35];
    server.work['runs'][0]['stops'][3]['position'] = null;
    await open(tester);
    await tap(tester, find.text('RUN-0001'));
    await tap(tester, find.byTooltip('Map'));
    expect(find.bySemanticsLabel('2. Sana Malik'), findsOneWidget);
    expect(find.text('Without a position, only in the list: 1'), findsOneWidget);
    await picture(tester, 'map');
    await close(tester);
  });
}
