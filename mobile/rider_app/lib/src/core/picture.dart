import 'dart:convert';

import 'money.dart';
import 'store.dart';

/// The rider's work: what the server said last, with everything on top that this phone has not had confirmed yet.
class Work {
  Work._(this.json, this.pending);

  /// Copies [picture] and plays [actions] on it. Playing an action that the picture already holds changes nothing.
  factory Work.from(Map<String, dynamic> picture, [List<QueuedAction> actions = const []]) {
    final json = jsonDecode(jsonEncode(picture)) as Map<String, dynamic>;
    final work = Work._(json, {});
    for (final action in actions) {
      if (action.state != 'refused') work._play(action);
    }
    return work;
  }

  final Map<String, dynamic> json;

  /// Stops with a result that the server has not confirmed yet.
  final Set<String> pending;

  Map<String, dynamic> get company => json['company'] as Map<String, dynamic>;
  Map<String, dynamic> get rider => json['rider'] as Map<String, dynamic>;
  Map<String, dynamic> get duty => json['duty'] as Map<String, dynamic>;
  Map<String, dynamic> get rules => json['rules'] as Map<String, dynamic>;
  Map<String, dynamic> get cash => json['cash'] as Map<String, dynamic>;
  List<Map<String, dynamic>> get notices => (json['notices'] as List).cast<Map<String, dynamic>>();
  List<Run> get runs => [for (final r in json['runs'] as List) Run(r as Map<String, dynamic>)];

  bool get onDuty => duty['state'] == 'available' || duty['state'] == 'break';
  bool get onBreak => duty['state'] == 'break';
  bool get needsSignature => _proofs.contains('signature');
  bool get needsPhoto => _proofs.contains('photo');
  bool get needsCode => _proofs.contains('code');
  bool get needsPosition => _proofs.contains('position');
  List<String> get _proofs => (rules['proofs'] as List).cast<String>();

  Map<String, String> get relations => _labels(rules['relations']);
  Map<String, String> reasons(String kind) => _labels((rules['reasons'] as Map)[kind]);
  List<String> get windows => (rules['windows'] as List).cast<String>();

  static Map<String, String> _labels(Object? map) => (map as Map).map((k, v) => MapEntry(k as String, v as String));

  Run? run(String id) => runs.where((r) => r.id == id).firstOrNull;
  Stop? stop(String id) => runs.expand((r) => r.stops).where((s) => s.id == id).firstOrNull;
  Run? runOf(String stop) => runs.where((r) => r.stops.any((s) => s.id == stop)).firstOrNull;

  /// The run to look at first: the one on the road, or the next.
  Run? get current => runs.where((r) => r.started).firstOrNull ?? runs.where((r) => r.planned).firstOrNull;

  List<({Money total, List<Map<String, dynamic>> items})> get held => [
    for (final h in (cash['held'] as List).cast<Map<String, dynamic>>()) (total: Money.json(h, 'total'), items: (h['items'] as List).cast<Map<String, dynamic>>()),
  ];

  void _play(QueuedAction a) {
    final d = a.data;
    final at = a.at.toUtc().toIso8601String();
    final waits = a.state == 'queued';
    switch (a.kind) {
      case 'duty.in':
        if (!onDuty) duty.addAll({'state': 'available', 'since': at});
      case 'duty.out':
        duty.addAll({'state': 'off', 'since': null, 'until': null});
      case 'break.start':
        duty['state'] = 'break';
      case 'break.end':
        duty['state'] = 'available';
      case 'run.load':
        for (final s in run(d['run'] as String)?.stops ?? const <Stop>[]) {
          if (s.kind == 'pickup') continue;
          final piece = s.pieceFor(d['code'] as String);
          if (piece == null) continue;
          piece['mine'] = true;
          if (s.isOpen && s.allMine) s.json['status'] = 'loaded';
        }
      case 'run.start':
        final r = run(d['run'] as String);
        if (r != null && r.planned) r.json.addAll({'status': 'started', 'started_at': at});
        if (!onDuty) duty.addAll({'state': 'available', 'since': at});
      case 'run.finish':
        run(d['run'] as String)?.json.addAll({'status': 'finished', 'finished_at': at});
      case 'stop.collect':
        final r = runOf(d['stop'] as String);
        final code = d['code'] as String;
        final target = r?.stops.where((s) => s.kind == 'pickup' && s.pieceFor(code) != null).firstOrNull;
        if (target != null) {
          target.pieceFor(code)!['mine'] = true;
          if (target.isOpen && target.allMine) _close(target, a, waits, 'done', {'outcome': 'done'}, target.due?.total, 'pickup');
        } else {
          // Another parcel of the same sender. Whether it belongs here, the server knows.
          final s = stop(d['stop'] as String);
          if (s != null && waits && !s.extra.contains(code)) (s.json['extra'] ??= <dynamic>[]).add(code);
        }
      case 'stop.collect_unbooked':
        final s = stop(d['stop'] as String);
        if (s != null && s.isOpen) _close(s, a, waits, 'done', {'outcome': 'done', 'parcels': d['parcels'], 'note': d['note']});
      case 'stop.deliver':
        final s = stop(d['stop'] as String);
        if (s == null || !s.isOpen) return;
        final due = s.due;
        final collected = due == null ? null : Money.of(d['collected'] as String? ?? '0', due.total.currency, due.total.digits);
        final taken = (d['pieces'] as List?)?.cast<String>();
        for (final piece in s.pieces) {
          if (taken == null || taken.contains(piece['code'])) piece.addAll({'mine': false, 'at': 'receiver'});
        }
        _close(
          s,
          a,
          waits,
          'done',
          {
            'outcome': taken != null && taken.length < s.pieces.length ? 'part' : 'done',
            'recipient': d['recipient'],
            'note': d['note'],
            'collected': collected == null || collected.isZero ? null : {'currency': collected.currency, 'digits': collected.digits, 'amount': collected.amount},
          },
          collected,
          s.kind == 'return' ? 'return' : 'delivery',
        );
      case 'stop.fail':
        final s = stop(d['stop'] as String);
        if (s != null && s.isOpen) _close(s, a, waits, 'failed', {'outcome': 'failed', 'reason': reasons(s.kind)[d['reason']], 'note': d['note']});
    }
  }

  void _close(Stop s, QueuedAction a, bool waits, String status, Map<String, dynamic> result, [Money? cash, String kind = 'delivery']) {
    final at = a.at.toUtc().toIso8601String();
    s.json.addAll({
      'status': status,
      'due': null,
      'result': {'at': at, ...result},
    });
    if (waits) pending.add(s.id);
    if (cash == null || cash.isZero) return;
    final held = this.cash['held'] as List;
    var pot = held.cast<Map<String, dynamic>>().where((h) => h['currency'] == cash.currency).firstOrNull;
    if (pot == null) held.add(pot = {'currency': cash.currency, 'digits': cash.digits, 'total': '0', 'items': <dynamic>[]});
    pot['total'] = (Money.json(pot, 'total') + cash).amount;
    // Without an id it cannot be handed in yet: the server has to know it first.
    (pot['items'] as List).add({'id': null, 'number': s.number ?? s.name, 'kind': kind, 'at': at, 'amount': cash.amount});
  }
}

class Run {
  const Run(this.json);
  final Map<String, dynamic> json;

  String get id => json['id'] as String;
  String get number => json['number'] as String;
  String get date => json['date'] as String;
  String get status => json['status'] as String;
  bool get planned => status == 'planned';
  bool get started => status == 'started';
  bool get finished => status == 'finished';
  List<Stop> get stops => [for (final s in json['stops'] as List) Stop(s as Map<String, dynamic>)];
  List<Stop> get open => stops.where((s) => s.isOpen).toList();
  List<Stop> get closed => stops.where((s) => !s.isOpen).toList();
  List<Stop> get toLoad => stops.where((s) => s.kind != 'pickup' && s.status == 'assigned').toList();

  /// Pieces the rider still has although no stop is open: the branch must scan them in.
  List<String> get carried => [
    for (final s in closed)
      for (final p in s.pieces)
        if (p['mine'] == true) p['code'] as String,
  ];
}

class Stop {
  const Stop(this.json);
  final Map<String, dynamic> json;

  String get id => json['id'] as String;
  String get kind => json['kind'] as String;
  String get status => json['status'] as String;
  bool get isOpen => status == 'assigned' || status == 'loaded';
  String get name => json['name'] as String;
  String? get number => json['number'] as String?;
  String? get phone => json['phone'] as String?;
  String? get instructions => json['instructions'] as String?;
  List<String> get lines => (json['lines'] as List).cast<String>();
  ({double latitude, double longitude})? get position {
    final p = json['position'] as List?;
    return p == null ? null : (latitude: (p[0] as num).toDouble(), longitude: (p[1] as num).toDouble());
  }

  List<Map<String, dynamic>> get pieces => (json['pieces'] as List).cast<Map<String, dynamic>>();
  List<String> get extra => ((json['extra'] as List?) ?? const []).cast<String>();
  bool get allMine => pieces.every((p) => p['mine'] == true || p['at'] == 'lost');
  Map<String, dynamic>? get result => json['result'] as Map<String, dynamic>?;

  /// What to take at the door, and the least of it when only some pieces are taken.
  ({Money total, Money least})? get due {
    final d = json['due'] as Map<String, dynamic>?;
    return d == null ? null : (total: Money.json(d, 'total'), least: Money.json(d, 'least'));
  }

  /// A code is the barcode of a piece, or the number of a parcel that is a single piece.
  Map<String, dynamic>? pieceFor(String code) => pieces.where((p) => p['code'] == code).firstOrNull ?? (number == code && pieces.length == 1 ? pieces.first : null);
}

/// What a scanner read. The QR code of a label holds the address of the tracking page with the number in it.
String scannedCode(String raw) {
  final uri = Uri.tryParse(raw.trim());
  final number = uri != null && uri.hasScheme ? uri.queryParameters['n'] : null;
  return plainDigits(number ?? raw).trim().toUpperCase();
}
