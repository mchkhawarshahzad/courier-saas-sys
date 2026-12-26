import 'package:material_ui/material_ui.dart';

import '../core/api.dart';
import '../core/app_state.dart';
import '../core/money.dart';
import '../core/picture.dart';
import '../core/sync.dart';
import 'deliver.dart';
import 'fail.dart';
import 'parts.dart';
import 'scanner.dart';

void openStop(BuildContext context, String id) => Navigator.push(context, MaterialPageRoute<void>(builder: (_) => StopScreen(id)));

/// Where, who, what to know, and what can be done there.
class StopScreen extends StatelessWidget {
  const StopScreen(this.id, {super.key});
  final String id;

  @override
  Widget build(BuildContext context) {
    final state = AppScope.of(context);
    final work = state.work;
    final stop = work?.stop(id);
    final run = work?.runOf(id);
    if (work == null || stop == null || run == null) {
      return ScreenPage(
        title: context.t('Stop'),
        children: [Empty(icon: Icons.search_off, title: context.t('This stop is not yours any more'), text: context.t('Your branch has changed the work.'))],
      );
    }
    final due = stop.due;
    final ready = stop.isOpen && run.started && (stop.kind == 'pickup' || stop.status == 'loaded');
    return ScreenPage(
      title: kindLabel(context, stop.kind),
      bottom: ready ? _Buttons(stop) : null,
      children: [
        const SyncLine(),
        if (stop.isOpen && !run.started) Notice(context.t('Results can be saved once the run has started.'), tone: Tone.plain),
        if (stop.isOpen && run.started && !ready) Notice(context.t('Scan this parcel onto the run first.'), icon: Icons.qr_code_scanner),
        Panel(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(stop.name, style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w700, height: 1.2)),
              if (stop.json['company'] != null) Text(stop.json['company'] as String, style: const TextStyle(fontSize: 16)),
              const SizedBox(height: 6),
              Text(stop.lines.map(own).join('\n'), style: const TextStyle(fontSize: 17, height: 1.4)),
              const SizedBox(height: 14),
              Row(
                children: [
                  if (stop.phone != null) ...[
                    Expanded(
                      child: OutlinedButton.icon(onPressed: () => call(context, stop.phone!), icon: const Icon(Icons.call_outlined), label: Text(context.t('Call'))),
                    ),
                    const SizedBox(width: 10),
                  ],
                  Expanded(
                    child: OutlinedButton.icon(onPressed: () => navigate(context, stop), icon: const Icon(Icons.navigation_outlined), label: Text(context.t('Navigate'))),
                  ),
                ],
              ),
            ],
          ),
        ),
        if (due != null) Notice(context.t('Collect {amount}', {'amount': '\u2066${due.total.format()}\u2069'}), icon: Icons.payments_outlined),
        if (stop.instructions != null) Notice(stop.instructions!, tone: Tone.plain, icon: Icons.sticky_note_2_outlined),
        if (stop.json['exchange'] == true) Notice(context.t('This is an exchange: the receiver also has a parcel to give back.'), tone: Tone.plain, icon: Icons.swap_horiz),
        if (!stop.isOpen) _Result(stop),
        _Facts(stop),
        if (stop.pieces.isNotEmpty) _Pieces(stop),
      ],
    );
  }
}

class _Buttons extends StatelessWidget {
  const _Buttons(this.stop);
  final Stop stop;

  @override
  Widget build(BuildContext context) {
    final unbooked = stop.kind == 'pickup' && stop.number == null;
    void open(Widget page) => Navigator.push(context, MaterialPageRoute<void>(builder: (_) => page));
    return Column(
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (stop.kind == 'pickup') ...[
          FilledButton.icon(onPressed: () => collectParcels(context, stop.id), icon: const Icon(Icons.qr_code_scanner), label: Text(context.t('Scan parcels'))),
          if (unbooked) ...[const SizedBox(height: 8), OutlinedButton(onPressed: () => open(CountScreen(stop.id)), child: Text(context.t('Parcels without a label')))],
        ] else
          FilledButton.icon(
            onPressed: () => open(DeliverScreen(stop.id)),
            icon: const Icon(Icons.how_to_reg_outlined),
            label: Text(stop.kind == 'return' ? context.t('Hand back') : context.t('Hand over')),
          ),
        const SizedBox(height: 8),
        OutlinedButton(onPressed: () => open(FailScreen(stop.id)), child: Text(stop.kind == 'pickup' ? context.t('Pickup not possible') : context.t('Could not hand over'))),
      ],
    );
  }
}

/// Collects parcels at the sender. Offline, a label that this phone does not know is checked later by the server.
Future<void> collectParcels(BuildContext context, String stop) => Navigator.push(
  context,
  MaterialPageRoute<void>(
    builder: (context) => ScannerScreen(
      title: context.t('Scan parcels'),
      onCode: (code) async {
        final state = AppScope.read(context);
        final before = state.work?.runOf(stop)?.stops.where((s) => s.kind == 'pickup' && s.pieceFor(code)?['mine'] == true).firstOrNull;
        if (before != null || (state.work?.stop(stop)?.extra.contains(code) ?? false)) return ScanReply(state.t('Already scanned.'), ok: true);
        final outcome = await state.perform('stop.collect', {'stop': stop, 'code': code}, place: await state.device.here());
        if (outcome is Refused) return ScanReply(outcome.message, ok: false);
        final now = state.work?.stop(stop);
        return ScanReply(state.t('{code} is collected.', {'code': '\u2066$code\u2069'}), ok: true, finished: now != null && now.number != null && !now.isOpen);
      },
    ),
  ),
);

/// Parcels that are not booked yet are only counted.
class CountScreen extends StatefulWidget {
  const CountScreen(this.stop, {super.key});
  final String stop;

  @override
  State<CountScreen> createState() => _CountScreenState();
}

class _CountScreenState extends State<CountScreen> {
  late final _count = TextEditingController(text: '${AppScope.read(context).work?.stop(widget.stop)?.json['expected_parcels'] ?? ''}');
  final _note = TextEditingController();
  String? _error;

  @override
  void dispose() {
    _count.dispose();
    _note.dispose();
    super.dispose();
  }

  Future<void> _save() async {
    final state = AppScope.read(context);
    final n = int.tryParse(plainDigits(_count.text).trim());
    if (n == null || n < 1 || n > 1000) return setState(() => _error = state.t('Enter a number from 1 to 1000.'));
    final outcome = await state.perform('stop.collect_unbooked', {
      'stop': widget.stop,
      'parcels': n,
      'note': _note.text.trim().isEmpty ? null : _note.text.trim(),
    }, place: await state.device.here());
    if (mounted && settled(context, outcome, state.t('Pickup saved.'))) Navigator.pop(context);
  }

  @override
  Widget build(BuildContext context) => ScreenPage(
    title: context.t('Parcels without a label'),
    bottom: BusyButton(label: context.t('Save pickup'), onPressed: _save),
    children: [
      Soft(context.t('These parcels are not booked yet. Count them; the branch books them when you arrive.')),
      const SizedBox(height: 16),
      TextField(
        controller: _count,
        keyboardType: TextInputType.number,
        decoration: InputDecoration(labelText: context.t('Number of parcels'), errorText: _error),
      ),
      const SizedBox(height: 14),
      TextField(
        controller: _note,
        maxLength: 500,
        maxLines: null,
        decoration: InputDecoration(labelText: context.t('Note (optional)')),
      ),
    ],
  );
}

class _Result extends StatelessWidget {
  const _Result(this.stop);
  final Stop stop;

  @override
  Widget build(BuildContext context) {
    final r = stop.result ?? const {};
    final collected = r['collected'] as Map<String, dynamic>?;
    final money = collected == null ? null : Money.json(collected);
    return Panel(
      title: context.t('Result'),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          ResultTag(stop),
          const SizedBox(height: 10),
          Facts([
            (context.t('When'), clock(context, r['at'] as String?, day: true), false),
            if (r['reason'] != null) (context.t('Reason'), r['reason'] as String, false),
            if (r['recipient'] != null) (context.t('Handed to'), r['recipient'] as String, false),
            if (r['parcels'] != null) (context.t('Parcels'), '${r['parcels']}', false),
            if (money != null && !money.isZero) (context.t('Money collected'), money.format(), true),
            if (r['note'] != null) (context.t('Note'), r['note'] as String, false),
          ]),
        ],
      ),
    );
  }
}

class _Facts extends StatelessWidget {
  const _Facts(this.stop);
  final Stop stop;

  @override
  Widget build(BuildContext context) {
    final j = stop.json;
    final facts = [
      if (stop.number != null) (context.t('Number'), stop.number!, true),
      if (stop.phone != null) (context.t('Phone'), stop.phone!, true),
      if (stop.isOpen && j['arrives_at'] != null) (context.t('Planned at about'), clock(context, j['arrives_at'] as String), true),
      if (j['window'] != null) (context.t('Wanted between'), j['window'] as String, true),
      if (j['service'] != null) (context.t('Service'), j['service'] as String, false),
      if (j['weight'] != null) (context.t('Weight'), '${double.parse('${j['weight']}')} kg', true),
      if (j['merchant'] != null) (context.t('Merchant'), j['merchant'] as String, false),
      if (j['expected_parcels'] != null) (context.t('Expected parcels'), '${j['expected_parcels']}', false),
      if (j['note'] != null) (context.t('Note'), j['note'] as String, false),
    ];
    return facts.isEmpty ? const SizedBox.shrink() : Panel(title: context.t('Details'), child: Facts(facts));
  }
}

/// Pairs of a label and a value; true = the value reads left to right.
class Facts extends StatelessWidget {
  const Facts(this.rows, {super.key});
  final List<(String, String, bool)> rows;

  @override
  Widget build(BuildContext context) => Column(
    children: [
      for (final (label, value, ltr) in rows)
        Padding(
          padding: const EdgeInsets.symmetric(vertical: 5),
          child: MergeSemantics(
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Expanded(flex: 2, child: Soft(label)),
                const SizedBox(width: 10),
                Expanded(
                  flex: 3,
                  child: Align(
                    alignment: AlignmentDirectional.centerStart,
                    child: ltr ? Ltr(value, style: const TextStyle(fontSize: 15.5)) : Text(value, style: const TextStyle(fontSize: 15.5)),
                  ),
                ),
              ],
            ),
          ),
        ),
    ],
  );
}

class _Pieces extends StatelessWidget {
  const _Pieces(this.stop);
  final Stop stop;

  @override
  Widget build(BuildContext context) => Panel(
    title: context.t('Pieces'),
    child: Column(
      children: [
        for (final p in stop.pieces)
          Padding(
            padding: const EdgeInsets.symmetric(vertical: 6),
            child: Wrap(
              alignment: WrapAlignment.spaceBetween,
              crossAxisAlignment: WrapCrossAlignment.center,
              spacing: 8,
              runSpacing: 4,
              children: [
                SizedBox(
                  width: double.infinity,
                  child: Wrap(
                    alignment: WrapAlignment.spaceBetween,
                    crossAxisAlignment: WrapCrossAlignment.center,
                    spacing: 8,
                    runSpacing: 4,
                    children: [
                      Ltr(p['code'] as String, style: const TextStyle(fontWeight: FontWeight.w600)),
                      p['mine'] == true ? Tag(context.t('With you'), tone: Tone.good) : (stop.isOpen ? Tag(context.t('To scan')) : const SizedBox.shrink()),
                    ],
                  ),
                ),
              ],
            ),
          ),
      ],
    ),
  );
}

/// The server sends a new one-time code to the receiver. Shown on the delivery form.
Future<void> sendCode(BuildContext context, String stop) async {
  final state = AppScope.read(context);
  try {
    final text = await state.api!.sendCode(stop);
    if (context.mounted) say(context, text);
  } on Offline {
    if (context.mounted) say(context, state.t('No connection. The receiver can ask your company for the code.'));
  } on ApiError catch (e) {
    if (context.mounted) say(context, e.message);
  }
}
