import 'dart:io';

import 'package:flutter/foundation.dart';
import 'package:flutter/widgets.dart';
import 'package:http/http.dart' as http;
import 'package:intl/date_symbol_data_local.dart';
import 'package:package_info_plus/package_info_plus.dart';
import 'package:path_provider/path_provider.dart';
import 'package:sqflite/sqflite.dart';

import 'src/app.dart';
import 'src/core/app_state.dart';
import 'src/core/device.dart';
import 'src/core/store.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  await initializeDateFormatting();
  await PhoneDevice.start();
  final support = await getApplicationSupportDirectory();
  final store = await Store.open(databaseFactory, '${await getDatabasesPath()}/rider.db', Directory('${support.path}/waiting'));
  final state = AppState(store: store, device: PhoneDevice(), client: http.Client(), version: (await PackageInfo.fromPlatform()).version, insecure: !kReleaseMode);
  runApp(RiderApp(state));
  await state.start();
}
