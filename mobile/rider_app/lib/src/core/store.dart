import 'dart:convert';
import 'dart:io';

import 'package:path/path.dart' as p;
import 'package:sqflite/sqflite.dart';

/// Something the rider did. It stays here until the server has said what became of it.
class QueuedAction {
  QueuedAction({required this.id, required this.uuid, required this.kind, required this.at, required this.data, required this.state, this.message});

  factory QueuedAction.row(Map<String, Object?> row) => QueuedAction(
    id: row['id'] as int,
    uuid: row['uuid'] as String,
    kind: row['kind'] as String,
    at: DateTime.parse(row['at'] as String),
    data: jsonDecode(row['data'] as String) as Map<String, dynamic>,
    state: row['state'] as String,
    message: row['message'] as String?,
  );

  final int id;
  final String uuid;
  final String kind;
  final DateTime at;
  final Map<String, dynamic> data;

  /// queued; sent = recorded by the server, kept until its new picture is here; refused = the same, but it did not count.
  final String state;
  final String? message;

  Map<String, dynamic> toJson() => {'uuid': uuid, 'kind': kind, 'at': at.toUtc().toIso8601String(), 'data': data};
}

class QueuedFile {
  const QueuedFile(this.uuid, this.kind, this.path);
  final String uuid;
  final String kind;
  final String path;
}

/// The database on the phone. Every row belongs to one rider of one company, so two people can share a phone.
class Store {
  Store(this._db, this.folder);

  static const int version = 1;

  final Database _db;

  /// Where signatures and photos wait.
  final Directory folder;

  static Future<Store> open(DatabaseFactory factory, String path, Directory folder) async {
    final db = await factory.openDatabase(
      path,
      options: OpenDatabaseOptions(
        version: version,
        onCreate: (db, _) async {
          await db.execute('CREATE TABLE facts (account TEXT NOT NULL, name TEXT NOT NULL, value TEXT NOT NULL, PRIMARY KEY (account, name))');
          await db.execute(
            'CREATE TABLE actions (id INTEGER PRIMARY KEY AUTOINCREMENT, account TEXT NOT NULL, uuid TEXT NOT NULL UNIQUE, kind TEXT NOT NULL, at TEXT NOT NULL, data TEXT NOT NULL, state TEXT NOT NULL, message TEXT)',
          );
          await db.execute(
            'CREATE TABLE files (uuid TEXT PRIMARY KEY, account TEXT NOT NULL, action TEXT NOT NULL, kind TEXT NOT NULL, name TEXT NOT NULL, sent INTEGER NOT NULL DEFAULT 0)',
          );
          await db.execute(
            'CREATE TABLE points (id INTEGER PRIMARY KEY AUTOINCREMENT, account TEXT NOT NULL, at TEXT NOT NULL, latitude REAL NOT NULL, longitude REAL NOT NULL, accuracy REAL)',
          );
        },
      ),
    );
    await folder.create(recursive: true);
    return Store(db, folder);
  }

  Future<void> close() => _db.close();

  Future<String?> fact(String account, String name) async {
    final rows = await _db.query('facts', where: 'account = ? AND name = ?', whereArgs: [account, name]);
    return rows.isEmpty ? null : rows.first['value'] as String;
  }

  Future<void> remember(String account, String name, String value) =>
      _db.insert('facts', {'account': account, 'name': name, 'value': value}, conflictAlgorithm: ConflictAlgorithm.replace);

  Future<Map<String, dynamic>?> picture(String account) async {
    final text = await fact(account, 'work');
    return text == null ? null : jsonDecode(text) as Map<String, dynamic>;
  }

  /// The new picture holds what was sent before it was asked for, so those actions go in the same step.
  Future<void> savePicture(String account, Map<String, dynamic>? json, String? etag, {required int upTo}) => _db.transaction((tx) async {
    if (json != null) {
      await tx.insert('facts', {'account': account, 'name': 'work', 'value': jsonEncode(json)}, conflictAlgorithm: ConflictAlgorithm.replace);
      await tx.insert('facts', {'account': account, 'name': 'etag', 'value': etag ?? ''}, conflictAlgorithm: ConflictAlgorithm.replace);
    }
    await tx.delete('actions', where: "account = ? AND state != 'queued' AND id <= ?", whereArgs: [account, upTo]);
  });

  /// Action and files in one step: after a crash either all of it is there or nothing.
  Future<QueuedAction> add(String account, String uuid, String kind, DateTime at, Map<String, dynamic> data, List<QueuedFile> files) async {
    final id = await _db.transaction((tx) async {
      for (final f in files) {
        await tx.insert('files', {'uuid': f.uuid, 'account': account, 'action': uuid, 'kind': f.kind, 'name': p.basename(f.path)});
      }
      return tx.insert('actions', {'account': account, 'uuid': uuid, 'kind': kind, 'at': at.toUtc().toIso8601String(), 'data': jsonEncode(data), 'state': 'queued'});
    });
    return QueuedAction(id: id, uuid: uuid, kind: kind, at: at, data: data, state: 'queued');
  }

  Future<List<QueuedAction>> actions(String account) async => [
    for (final row in await _db.query('actions', where: 'account = ?', whereArgs: [account], orderBy: 'id')) QueuedAction.row(row),
  ];

  Future<int> waiting(String account) async => Sqflite.firstIntValue(await _db.rawQuery("SELECT COUNT(*) FROM actions WHERE account = ? AND state = 'queued'", [account])) ?? 0;

  Future<void> finish(QueuedAction action, String state, String? message) async {
    await _db.update('actions', {'state': state, 'message': message}, where: 'id = ?', whereArgs: [action.id]);
    await _dropFiles(action.uuid);
  }

  /// The rider is putting a mistake right on the form, so this attempt never happened.
  Future<void> forget(QueuedAction action) async {
    await _db.delete('actions', where: 'id = ?', whereArgs: [action.id]);
    await _dropFiles(action.uuid);
  }

  Future<List<QueuedFile>> unsentFiles(String action) async => [
    for (final row in await _db.query('files', where: 'action = ? AND sent = 0', whereArgs: [action]))
      QueuedFile(row['uuid'] as String, row['kind'] as String, p.join(folder.path, row['name'] as String)),
  ];

  Future<void> fileSent(String uuid) => _db.update('files', {'sent': 1}, where: 'uuid = ?', whereArgs: [uuid]);

  Future<void> sendFilesAgain(String action) => _db.update('files', {'sent': 0}, where: 'action = ?', whereArgs: [action]);

  /// The files of this action no longer exist, so it goes without them.
  Future<void> dropFileNames(QueuedAction action) async {
    final data = {...action.data}..removeWhere((k, _) => k == 'signature' || k == 'photo');
    await _db.update('actions', {'data': jsonEncode(data)}, where: 'id = ?', whereArgs: [action.id]);
    await _dropFiles(action.uuid);
  }

  Future<void> _dropFiles(String action) async {
    for (final row in await _db.query('files', where: 'action = ?', whereArgs: [action])) {
      final file = File(p.join(folder.path, row['name'] as String));
      if (await file.exists()) await file.delete();
    }
    await _db.delete('files', where: 'action = ?', whereArgs: [action]);
  }

  Future<void> addPoint(String account, DateTime at, double latitude, double longitude, double? accuracy) =>
      _db.insert('points', {'account': account, 'at': at.toUtc().toIso8601String(), 'latitude': latitude, 'longitude': longitude, 'accuracy': accuracy});

  Future<List<Map<String, Object?>>> points(String account, {int limit = 300}) => _db.query('points', where: 'account = ?', whereArgs: [account], orderBy: 'id', limit: limit);

  Future<void> dropPoints(String account, int upTo) => _db.delete('points', where: 'account = ? AND id <= ?', whereArgs: [account, upTo]);

  /// Addresses and names of receivers do not stay on a phone that is signed out. Unsent actions do.
  Future<void> clear(String account) => _db.transaction((tx) async {
    await tx.delete('facts', where: 'account = ?', whereArgs: [account]);
    await tx.delete('points', where: 'account = ?', whereArgs: [account]);
    await tx.delete('actions', where: "account = ? AND state != 'queued'", whereArgs: [account]);
  });
}
