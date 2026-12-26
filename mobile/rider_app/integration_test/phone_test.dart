import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/testing.dart';
import 'package:integration_test/integration_test.dart';
import 'package:intl/date_symbol_data_local.dart';
import 'package:material_ui/material_ui.dart';
import 'package:mobile_scanner/mobile_scanner.dart';
import 'package:path_provider/path_provider.dart';
import 'package:rider_app/src/app.dart';
import 'package:rider_app/src/core/app_state.dart';
import 'package:rider_app/src/core/device.dart';
import 'package:rider_app/src/core/picture.dart';
import 'package:rider_app/src/core/store.dart';
import 'package:rider_app/src/ui/signature.dart';
import 'package:sqflite/sqflite.dart';

import '../test/office.dart';
import 'label.dart';

/// The app on a phone or an emulator, with the real keystore, database, location and camera. Only the server is a stand-in.
/// tool/on_android.sh starts it and presses the buttons that belong to the phone and not to the app.
void main() {
  IntegrationTestWidgetsFlutterBinding.ensureInitialized();

  testWidgets('a rider signs in, is located, delivers with a photo and scans', (tester) async {
    await initializeDateFormatting();
    final office = Server();
    // A simulator of an iPhone has no camera.
    final camera = Platform.isAndroid;
    office.work['rules']['proofs'] = ['signature', if (camera) 'photo', 'position'];
    final support = await getApplicationSupportDirectory();
    final file = '${await getDatabasesPath()}/test.db';
    await deleteDatabase(file);
    final store = await Store.open(databaseFactory, file, Directory('${support.path}/test-waiting'));
    AppState start() => AppState(store: store, device: PhoneDevice(), client: MockClient(office.answer), version: '1.0.0', poll: const Duration(hours: 1));

    Future<void> until(String what, Future<bool> Function() ready, {int seconds = 60}) async {
      for (final watch = Stopwatch()..start(); !await ready();) {
        if (watch.elapsed.inSeconds > seconds) {
          final texts = find.byType(Text).evaluate().map((e) => (e.widget as Text).data).nonNulls.join(' | ');
          fail('Waited in vain for: $what. On the screen: $texts');
        }
        await tester.pump(const Duration(milliseconds: 200));
      }
      debugPrint('OK: $what');
    }

    Future<void> see(Finder finder) => until('$finder', () async => finder.evaluate().isNotEmpty);

    Future<void> tap(Finder finder) async {
      for (var i = 0; i < 12 && finder.evaluate().isEmpty; i++) {
        final list = find.byType(Scrollable).hitTestable();
        if (list.evaluate().isNotEmpty) await tester.drag(list.first, const Offset(0, -250));
        await tester.pump(const Duration(milliseconds: 400));
      }
      await see(finder);
      await tester.ensureVisible(finder.first);
      await tester.pump(const Duration(milliseconds: 400));
      await tester.tap(finder.first);
      await tester.pump(const Duration(milliseconds: 600));
    }

    // Development servers have names like this one.
    if (Platform.isAndroid) expect((await InternetAddress.lookup('karakoram.courier.localhost')).any((a) => a.isLoopback), isTrue);
    var state = start();
    await state.device.keepSecret('token', null);
    await tester.pumpWidget(RiderApp(state));
    await state.start();
    await see(find.text('Continue'));
    await tester.enterText(find.byType(TextField), 'alpha.example.com');
    await tap(find.text('Continue'));
    await see(find.text('Alpha Couriers'));
    await tester.enterText(find.byType(TextField).first, 'bilal@example.com');
    await tester.enterText(find.byType(TextField).last, 'right');
    await tap(find.text('Sign in'));
    await see(find.text('On shift'));
    expect(await state.device.phoneName(), isNotEmpty);

    // The location, from the question of the phone to a point in the database.
    await until('a position on shift', () async => (await store.points(state.account!)).isNotEmpty || office.positions > 0, seconds: 120);

    await tap(find.text('Rafiq Ahmed'));
    await tap(find.text('Hand over'));
    await tester.enterText(find.byType(TextField).first, '1500');
    FocusManager.instance.primaryFocus?.unfocus();
    await tester.pump(const Duration(seconds: 1));
    await tester.ensureVisible(find.byType(SignaturePad));
    await tester.pump(const Duration(seconds: 1));
    final finger = await tester.startGesture(tester.getCenter(find.byType(SignaturePad)) - const Offset(80, 0));
    for (var i = 0; i < 16; i++) {
      await finger.moveBy(Offset(10, i.isEven ? 14 : -14));
    }
    await finger.up();
    if (camera) {
      await tap(find.text('Take a photo'));
      await until('the photo', () async => find.text('Take another photo').evaluate().isNotEmpty, seconds: 180);
    }
    await tap(find.text('Save delivery'));
    await until('the delivery at the office', () async => office.actions.any((a) => a['kind'] == 'stop.deliver'), seconds: 90);
    final delivery = office.actions.firstWhere((a) => a['kind'] == 'stop.deliver')['data'] as Map;
    expect(delivery['collected'], '1500.0000');
    expect(delivery['latitude'], isNotNull);
    expect(office.uploads, hasLength(camera ? 2 : 1));

    // The label of the platform, read by the same engine that looks at the camera.
    final picture = File('${support.path}/label.png')..writeAsBytesSync(base64Decode(label));
    final reader = MobileScannerController(autoStart: false);
    if (Platform.isIOS) {
      // Apple's reader does not run on a simulator, and the package says so. Reading a label on an iPhone needs a real one.
      await expectLater(reader.analyzeImage(picture.path), throwsUnsupportedError);
      debugPrint('NOT TESTED HERE: reading a label, which an iPhone simulator cannot do');
    } else {
      final found = await reader.analyzeImage(picture.path);
      expect(found?.barcodes.map((b) => scannedCode(b.rawValue!)).toSet(), {'TRK2600001372'});
      expect(found!.barcodes.map((b) => b.format).toSet(), containsAll([BarcodeFormat.code128, BarcodeFormat.qrCode]));
    }
    await reader.dispose();

    // Started again, the rider is still signed in: the token comes from the keystore.
    await tester.pumpWidget(const SizedBox());
    state.dispose();
    await tester.pump(const Duration(seconds: 1));
    state = start();
    await tester.pumpWidget(RiderApp(state));
    await state.start();
    await see(find.text('On shift'));

    if (camera) {
      await tap(find.text('RUN-0002'));
      await tap(find.text('Scan parcels'));
      await until('the running camera', () async {
        final scanner = find.byType(MobileScanner).evaluate();
        return scanner.isNotEmpty && (scanner.first.widget as MobileScanner).controller!.value.isRunning;
      }, seconds: 120);
      await tester.enterText(find.byType(TextField), 'ALP500-1');
      await tap(find.text('Add'));
      await see(find.textContaining('is on board. Still to scan: 1'));
    }

    await tester.pumpWidget(const SizedBox());
    state.dispose();
    await tester.pump(const Duration(seconds: 1));
  }, timeout: const Timeout(Duration(minutes: 12)));
}
