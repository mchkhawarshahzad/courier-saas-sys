import 'dart:async';
import 'dart:io';
import 'dart:math';

import 'package:uuid/uuid.dart';

import 'api.dart';
import 'store.dart';

/// What became of an action that the rider is waiting for.
sealed class Outcome {
  const Outcome();
}

/// The server has it.
class Recorded extends Outcome {
  const Recorded();
}

/// No connection: it is on the phone and goes out by itself.
class Kept extends Outcome {
  const Kept();
}

/// It does not count, and nothing is stored: the rider puts it right.
class Refused extends Outcome {
  const Refused(this.message);
  final String message;
}

enum Trouble { none, offline, server, signedOut, update, plan, closed }

/// Sends what the rider did, in order, and fetches the work after it. One run at a time.
class Sync {
  Sync(this.store, this.api, this.account, {required this.onChange, this.now = DateTime.now});

  final Store store;
  final Api api;
  final String account;
  final Future<void> Function() onChange;
  final DateTime Function() now;

  static const int batch = 20;

  /// Actions the rider still sees on the screen. Only since this start of the app: after a restart nobody does.
  final Map<String, Completer<Outcome>> _watched = {};
  Future<void>? _running;
  bool _again = false;
  Timer? _retry;
  int _failures = 0;
  bool _closed = false;

  Trouble trouble = Trouble.none;
  String? message;
  DateTime? lastSuccess;

  /// Stores the action, then tries to send it. A mistake comes back as [Refused] only while the rider is watching.
  Future<Outcome> perform(String kind, Map<String, dynamic> data, {Map<String, String> files = const {}, bool watch = true}) async {
    const uuid = Uuid();
    final id = uuid.v4();
    final named = {for (final kind in files.keys) kind: uuid.v4()};
    final moved = <QueuedFile>[];
    for (final MapEntry(key: kind, value: path) in files.entries) {
      final target = '${store.folder.path}/${named[kind]}.${kind == 'signature' ? 'png' : 'jpg'}';
      await File(path).copy(target);
      moved.add(QueuedFile(named[kind]!, kind, target));
    }
    final action = await store.add(account, id, kind, now(), {...data, ...named}, moved);
    final result = Completer<Outcome>();
    if (watch) _watched[action.uuid] = result;
    await onChange();
    unawaited(sync());
    return watch ? result.future : const Kept();
  }

  /// Runs now, or once more after the run that is under way.
  Future<void> sync() {
    if (_closed) return Future.value();
    if (_running != null) {
      _again = true;
      return _running!;
    }
    _retry?.cancel();
    return _running = _loop().whenComplete(() => _running = null);
  }

  Future<void> _loop() async {
    do {
      _again = false;
      _retry?.cancel();
      try {
        await _sendActions();
        await _sendPoints();
        await _fetchWork();
        trouble = Trouble.none;
        message = null;
        _failures = 0;
        lastSuccess = now();
      } on Offline {
        _stop(Trouble.offline);
      } on ApiError catch (e) {
        _stop(switch (e) {
          ApiError(signedOut: true) => Trouble.signedOut,
          ApiError(status: 426) => Trouble.update,
          ApiError(code: 'plan') => Trouble.plan,
          ApiError(code: 'company_closed') => Trouble.closed,
          _ => Trouble.server,
        }, e.message);
      } finally {
        // Whoever still waits is told that it is kept; it goes out later without them.
        if (trouble != Trouble.none) {
          for (final w in _watched.values) {
            if (!w.isCompleted) w.complete(const Kept());
          }
          _watched.clear();
        }
        if (!_closed) await onChange();
      }
    } while (_again && trouble != Trouble.signedOut && !_closed);
  }

  void _stop(Trouble what, [String? why]) {
    trouble = what;
    message = why;
    _failures++;
    if (what == Trouble.signedOut || _closed) return;
    // 15 seconds, then longer and longer, up to five minutes. A new connection or action does not wait for it.
    _retry?.cancel();
    _retry = Timer(Duration(seconds: min(300, 15 * pow(2, min(_failures - 1, 5)).toInt())), sync);
  }

  Future<void> _sendActions() async {
    final missing = <String, int>{};
    while (true) {
      final queue = (await store.actions(account)).where((a) => a.state == 'queued').toList();
      if (queue.isEmpty) return;
      // Watched and unwatched actions differ in what happens to a refusal, so they never share a batch.
      final watched = _isWatched(queue.first);
      final part = queue.takeWhile((a) => _isWatched(a) == watched).take(batch).toList();
      for (final action in part) {
        for (final file in await store.unsentFiles(action.uuid)) {
          // A file that is gone cannot be sent; the server then says that it is missing.
          if (await File(file.path).exists()) await api.upload(file.uuid, file.kind, File(file.path));
          await store.fileSent(file.uuid);
        }
      }
      final results = {
        for (final r in await api.actions([for (final a in part) a.toJson()], attended: watched)) r.uuid: r,
      };
      for (final action in part) {
        final result = results[action.uuid];
        switch (result?.status) {
          case 'done':
            await store.finish(action, 'sent', null);
            _answer(action, const Recorded());
          case 'refused' when watched:
            await store.forget(action);
            _answer(action, Refused(result!.message ?? ''));
          case 'refused':
            await store.finish(action, 'refused', result!.message);
          case 'missing' when (missing[action.uuid] = (missing[action.uuid] ?? 0) + 1) < 3:
            await store.sendFilesAgain(action.uuid);
          case 'missing' when missing[action.uuid] == 3:
            // The file is lost on the phone. Sent without it, the delivery at least reaches the staff.
            await store.dropFileNames(action);
          default:
            throw ApiError(500, result?.message ?? '');
        }
      }
      if (!_closed) await onChange();
    }
  }

  bool _isWatched(QueuedAction a) => _watched.containsKey(a.uuid);

  void _answer(QueuedAction action, Outcome outcome) {
    final waiting = _watched.remove(action.uuid);
    if (waiting != null && !waiting.isCompleted) waiting.complete(outcome);
  }

  Future<void> _sendPoints() async {
    while (true) {
      final points = await store.points(account);
      if (points.isEmpty) return;
      await api.positions([
        for (final p in points) {'at': p['at'], 'latitude': p['latitude'], 'longitude': p['longitude'], 'accuracy': p['accuracy']},
      ]);
      await store.dropPoints(account, points.last['id'] as int);
    }
  }

  Future<void> _fetchWork() async {
    final before = await store.actions(account);
    final work = await api.work(await store.fact(account, 'etag'));
    if (_closed) return;
    await store.savePicture(account, work?.json, work?.etag, upTo: before.isEmpty ? 0 : before.last.id);
  }

  /// Stops, and waits for a request that is under way.
  Future<void> close() async {
    _closed = true;
    _retry?.cancel();
    for (final w in _watched.values) {
      if (!w.isCompleted) w.complete(const Kept());
    }
    _watched.clear();
    await _running;
  }
}
