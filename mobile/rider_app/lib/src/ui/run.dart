import 'package:flutter_map/flutter_map.dart';
import 'package:latlong2/latlong.dart';
import 'package:material_ui/material_ui.dart';

import '../core/app_state.dart';
import '../core/money.dart';
import '../core/picture.dart';
import '../core/sync.dart';
import 'parts.dart';
import 'scanner.dart';
import 'stop.dart';

class RunCard extends StatelessWidget {
  const RunCard(this.run, {this.big = false, super.key});
  final Run run;
  final bool big;

  @override
  Widget build(BuildContext context) {
    final done = run.closed.length, all = run.stops.length;
    int left(String kind) => run.open.where((s) => s.kind == kind).length;
    final due = <String, Money>{};
    for (final s in run.open) {
      final total = s.due?.total;
      if (total != null) due[total.currency] = due.containsKey(total.currency) ? due[total.currency]! + total : total;
    }
    return Panel(
      padding: EdgeInsets.zero,
      child: InkWell(
        onTap: () => Navigator.push(context, MaterialPageRoute<void>(builder: (_) => RunScreen(run.id))),
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Wrap(
                alignment: WrapAlignment.spaceBetween,
                crossAxisAlignment: WrapCrossAlignment.center,
                spacing: 8,
                runSpacing: 6,
                children: [
                  Text(dayLabel(context, run.date), style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w600)),
                  Tag(runLabel(context, run), tone: run.started ? Tone.good : Tone.plain),
                ],
              ),
              Ltr(run.number, style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant)),
              if (big) ...[
                const SizedBox(height: 14),
                Semantics(
                  label: context.t('{done} of {all} stops done', {'done': done, 'all': all}),
                  child: ExcludeSemantics(
                    child: ClipRRect(
                      borderRadius: BorderRadius.circular(4),
                      child: LinearProgressIndicator(value: all == 0 ? 0 : done / all, minHeight: 8),
                    ),
                  ),
                ),
                const SizedBox(height: 8),
                Soft(context.t('{done} of {all} stops done', {'done': done, 'all': all})),
              ],
              const SizedBox(height: 10),
              Wrap(
                spacing: 6,
                runSpacing: 6,
                children: [
                  if (left('delivery') > 0) Tag(context.t('Deliveries: {n}', {'n': left('delivery')})),
                  if (left('pickup') > 0) Tag(context.t('Pickups: {n}', {'n': left('pickup')})),
                  if (left('return') > 0) Tag(context.t('Returns: {n}', {'n': left('return')})),
                  for (final m in due.values) Tag(context.t('To collect: {amount}', {'amount': '\u2066${m.format()}\u2069'}), tone: Tone.care),
                ],
              ),
            ],
          ),
        ),
      ),
    );
  }
}

String runLabel(BuildContext context, Run run) => run.started ? context.t('On the road') : (run.finished ? context.t('Finished') : context.t('Planned'));

class RunScreen extends StatefulWidget {
  const RunScreen(this.id, {super.key});
  final String id;

  @override
  State<RunScreen> createState() => _RunScreenState();
}

class _RunScreenState extends State<RunScreen> {
  bool _map = false;

  @override
  Widget build(BuildContext context) {
    final state = AppScope.of(context);
    final run = state.work?.run(widget.id);
    if (run == null) {
      return ScreenPage(
        title: context.t('Run'),
        children: [Empty(icon: Icons.search_off, title: context.t('This run is not yours any more'), text: context.t('Your branch has changed the work.'))],
      );
    }
    final open = run.open, closed = run.closed, toLoad = run.toLoad;
    return ScreenPage(
      title: dayLabel(context, run.date),
      actions: [
        IconButton(tooltip: _map ? context.t('List') : context.t('Map'), onPressed: () => setState(() => _map = !_map), icon: Icon(_map ? Icons.list : Icons.map_outlined)),
      ],
      bottom: _bottom(context, state, run),
      children: [
        const SyncLine(),
        if (_map) RouteMap(run, tiles: state.work!.company['map_tiles'] as String?),
        if (toLoad.isNotEmpty && !run.finished)
          Panel(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Heading(context.t('Load your parcels')),
                const SizedBox(height: 4),
                Soft(context.t('Still to scan: {n}. Only scanned parcels can be delivered.', {'n': toLoad.length})),
                const SizedBox(height: 12),
                FilledButton.icon(onPressed: () => _load(context, run), icon: const Icon(Icons.qr_code_scanner), label: Text(context.t('Scan parcels'))),
              ],
            ),
          ),
        if (open.isNotEmpty) Panel(title: context.t('Open stops'), padding: const EdgeInsets.only(top: 4), child: _list(run, open)),
        if (closed.isNotEmpty) Panel(title: context.t('Done'), padding: const EdgeInsets.only(top: 4), child: _list(run, closed)),
        if (run.stops.isEmpty)
          Panel(
            child: Empty(icon: Icons.inbox_outlined, title: context.t('No stops'), text: context.t('New work appears here by itself.')),
          ),
      ],
    );
  }

  Widget _list(Run run, List<Stop> stops) => Column(
    children: [
      for (final (i, s) in stops.indexed) ...[if (i > 0) const Divider(), StopTile(s, index: run.stops.indexWhere((x) => x.id == s.id) + 1, onTap: () => openStop(context, s.id))],
    ],
  );

  Widget? _bottom(BuildContext context, AppState state, Run run) {
    if (run.planned) {
      return BusyButton(
        icon: Icons.play_arrow,
        label: context.t('Start run'),
        onPressed: () async {
          final left = run.toLoad.length;
          if (left > 0 &&
              !await _sure(
                context,
                context.t('Start without all parcels?'),
                context.t('Not scanned: {n}. They stay at the branch and leave this run.', {'n': left}),
                context.t('Start run'),
              )) {
            return;
          }
          final place = await state.device.here();
          final outcome = await state.perform('run.start', {
            'run': run.id,
            'stops': [for (final s in run.stops) s.id],
          }, place: place);
          if (context.mounted) settled(context, outcome, context.t('Have a good trip.'));
        },
      );
    }
    if (run.started && run.open.isEmpty) {
      return BusyButton(
        icon: Icons.flag_outlined,
        label: context.t('Finish run'),
        onPressed: () async {
          // Without a connection the phone cannot know whether the branch has scanned them in.
          if (state.offline && run.carried.isNotEmpty) {
            await _tell(
              context,
              context.t('You still have parcels'),
              context.t('Bring them back first. The run can be finished once the branch has scanned them: {codes}', {'codes': run.carried.join(', ')}),
            );
            return;
          }
          final place = await state.device.here();
          final outcome = await state.perform('run.finish', {'run': run.id}, place: place);
          if (context.mounted && settled(context, outcome, context.t('Run finished. Thank you.'))) Navigator.maybePop(context);
        },
      );
    }
    return null;
  }

  Future<void> _load(BuildContext context, Run run) => Navigator.push(
    context,
    MaterialPageRoute<void>(
      builder: (context) {
        return ScannerScreen(
          title: context.t('Scan parcels'),
          onCode: (code) async {
            final state = AppScope.read(context);
            final now = state.work?.run(run.id);
            final stop = now?.stops.where((s) => s.kind != 'pickup' && s.pieceFor(code) != null).firstOrNull;
            if (stop == null && state.offline) return ScanReply(state.t('This parcel is not on your run. Put it aside.'), ok: false);
            if (stop != null && stop.pieceFor(code)!['mine'] == true) return ScanReply(state.t('Already scanned.'), ok: true, finished: now!.toLoad.isEmpty);
            final outcome = await state.perform('run.load', {'run': run.id, 'code': code});
            if (outcome is Refused) return ScanReply(outcome.message, ok: false);
            final left = state.work?.run(run.id)?.toLoad.length ?? 0;
            return ScanReply(
              left == 0 ? state.t('All parcels are scanned.') : state.t('{code} is on board. Still to scan: {n}', {'code': '\u2066$code\u2069', 'n': left}),
              ok: true,
              finished: left == 0,
            );
          },
        );
      },
    ),
  );
}

Future<bool> _sure(BuildContext context, String title, String text, String yes) async =>
    await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text(title),
        content: Text(text),
        actions: [
          TextButton(onPressed: () => Navigator.pop(context, false), child: Text(context.t('Back'))),
          FilledButton(onPressed: () => Navigator.pop(context, true), child: Text(yes)),
        ],
      ),
    ) ??
    false;

Future<void> _tell(BuildContext context, String title, String text) => showDialog<void>(
  context: context,
  builder: (context) => AlertDialog(
    title: Text(title),
    content: Text(text),
    actions: [FilledButton(onPressed: () => Navigator.pop(context), child: Text(context.t('OK')))],
  ),
);

/// The stops in the order of the run. The lines show the order, not the roads.
class RouteMap extends StatelessWidget {
  const RouteMap(this.run, {required this.tiles, super.key});
  final Run run;
  final String? tiles;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final points = [
      for (final (i, s) in run.stops.indexed)
        if (s.position != null) (n: i + 1, stop: s, at: LatLng(s.position!.latitude, s.position!.longitude)),
    ];
    final without = run.stops.length - points.length;
    if (points.isEmpty || tiles == null) return Notice(context.t('The map has no position for these addresses. Use the list.'), tone: Tone.plain);
    return Panel(
      padding: EdgeInsets.zero,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          SizedBox(
            height: 320,
            child: FlutterMap(
              options: MapOptions(
                initialCameraFit: points.length > 1 ? CameraFit.coordinates(coordinates: [for (final p in points) p.at], padding: const EdgeInsets.all(44), maxZoom: 16) : null,
                initialCenter: points.first.at,
                initialZoom: 15,
                interactionOptions: const InteractionOptions(flags: InteractiveFlag.all & ~InteractiveFlag.rotate),
              ),
              children: [
                TileLayer(urlTemplate: tiles, userAgentPackageName: 'com.couriersaas.rider_app'),
                PolylineLayer(
                  polylines: [
                    Polyline(
                      points: [for (final p in points) p.at],
                      strokeWidth: 3,
                      color: scheme.primary.withValues(alpha: .6),
                      pattern: StrokePattern.dashed(segments: const [8, 6]),
                    ),
                  ],
                ),
                MarkerLayer(
                  markers: [
                    for (final p in points)
                      Marker(
                        point: p.at,
                        width: 48,
                        height: 48,
                        child: Semantics(
                          button: true,
                          label: '${p.n}. ${p.stop.name}',
                          child: GestureDetector(
                            onTap: () => openStop(context, p.stop.id),
                            child: Center(
                              child: ExcludeSemantics(
                                child: Container(
                                  width: 32,
                                  height: 32,
                                  alignment: Alignment.center,
                                  decoration: BoxDecoration(
                                    shape: BoxShape.circle,
                                    color: p.stop.isOpen ? scheme.primary : scheme.surfaceContainerLowest,
                                    border: Border.all(color: p.stop.isOpen ? Colors.white : scheme.primary, width: 2),
                                  ),
                                  child: p.stop.isOpen
                                      ? Text(
                                          '${p.n}',
                                          textScaler: TextScaler.noScaling,
                                          style: TextStyle(color: scheme.onPrimary, fontWeight: FontWeight.w700),
                                        )
                                      : Icon(p.stop.status == 'failed' ? Icons.close : Icons.check, size: 18, color: scheme.primary),
                                ),
                              ),
                            ),
                          ),
                        ),
                      ),
                  ],
                ),
                SimpleAttributionLayer(builder: (_) => const Text('© OpenStreetMap contributors', style: TextStyle(fontSize: 12))),
              ],
            ),
          ),
          if (without > 0) Padding(padding: const EdgeInsets.all(12), child: Soft(context.t('Without a position, only in the list: {n}', {'n': without}))),
        ],
      ),
    );
  }
}
