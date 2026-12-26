import 'package:material_ui/material_ui.dart';

import '../core/app_state.dart';
import 'parts.dart';

/// Actions that did not count any more when they arrived, and what the branch said about them.
class MessagesScreen extends StatelessWidget {
  const MessagesScreen({super.key});

  static String label(BuildContext context, String kind) => switch (kind) {
    'stop.deliver' => context.t('Hand over'),
    'stop.fail' => context.t('Could not hand over'),
    'stop.collect' || 'stop.collect_unbooked' => context.t('Pickup'),
    'run.load' => context.t('Scan parcels'),
    'run.start' => context.t('Start run'),
    'run.finish' => context.t('Finish run'),
    _ => context.t('Shift'),
  };

  @override
  Widget build(BuildContext context) {
    final state = AppScope.of(context);
    final known = {for (final n in state.work?.notices ?? const <Map<String, dynamic>>[]) n['uuid']};
    final fresh = state.actions.where((a) => a.state == 'refused' && !known.contains(a.uuid));
    final notices = [
      for (final a in fresh) {'kind': a.kind, 'at': a.at.toIso8601String(), 'status': 'refused', 'message': a.message, 'answer': null, 'about': null},
      ...?state.work?.notices,
    ];
    return ScreenPage(
      title: context.t('Messages'),
      children: [
        const SyncLine(),
        if (notices.isEmpty)
          Panel(
            child: Empty(icon: Icons.done_all, title: context.t('No messages'), text: context.t('Everything you recorded has counted.')),
          ),
        for (final n in notices)
          Panel(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Wrap(
                  alignment: WrapAlignment.spaceBetween,
                  spacing: 8,
                  runSpacing: 6,
                  children: [
                    Text(label(context, n['kind'] as String), style: const TextStyle(fontSize: 16.5, fontWeight: FontWeight.w600)),
                    n['status'] == 'refused'
                        ? Tag(context.t('With your branch'), tone: Tone.care)
                        : Tag(n['status'] == 'done' ? context.t('Counted after all') : context.t('Settled'), tone: Tone.good),
                  ],
                ),
                Soft('${clock(context, n['at'] as String?, day: true)}${n['about'] == null ? '' : ' · \u2068${n['about']}\u2069'}'),
                if (n['message'] != null) Padding(padding: const EdgeInsets.only(top: 8), child: Text(n['message'] as String)),
                if (n['answer'] != null)
                  Padding(
                    padding: const EdgeInsets.only(top: 8),
                    child: Text('${context.t('Your branch')}: ${n['answer']}', style: const TextStyle(fontWeight: FontWeight.w600)),
                  ),
              ],
            ),
          ),
      ],
    );
  }
}
