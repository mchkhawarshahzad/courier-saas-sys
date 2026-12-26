import 'package:material_ui/material_ui.dart';

import '../core/app_state.dart';
import '../core/picture.dart';
import '../core/sync.dart';
import 'cash.dart';
import 'history.dart';
import 'messages.dart';
import 'parts.dart';
import 'run.dart';
import 'settings.dart';
import 'stop.dart';

class HomeScreen extends StatefulWidget {
  const HomeScreen({super.key});

  @override
  State<HomeScreen> createState() => _HomeScreenState();
}

class _HomeScreenState extends State<HomeScreen> {
  int _tab = 0;

  @override
  Widget build(BuildContext context) {
    final state = AppScope.of(context);
    final work = state.work;
    if (work == null) {
      return Scaffold(
        appBar: AppBar(title: Text(state.company?.name ?? '')),
        body: Center(
          child: state.trouble == Trouble.none
              ? CircularProgressIndicator(semanticsLabel: context.t('Loading your work'))
              : Padding(
                  padding: const EdgeInsets.all(20),
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      const SyncLine(),
                      Soft(context.t('Your work is loaded as soon as there is a connection.'), align: TextAlign.center),
                      const SizedBox(height: 16),
                      OutlinedButton(onPressed: () => state.sync?.sync(), child: Text(context.t('Try now'))),
                      TextButton(onPressed: state.signOut, child: Text(context.t('Sign out'))),
                    ],
                  ),
                ),
        ),
      );
    }
    final open = work.notices.where((n) => n['status'] == 'refused').length;
    return Scaffold(
      body: switch (_tab) {
        0 => TodayPage(work),
        1 => CashPage(work),
        2 => const HistoryPage(),
        _ => SettingsPage(work),
      },
      bottomNavigationBar: NavigationBar(
        selectedIndex: _tab,
        onDestinationSelected: (i) => setState(() => _tab = i),
        destinations: [
          NavigationDestination(
            icon: Badge(isLabelVisible: open > 0, label: Text('$open'), child: const Icon(Icons.route_outlined)),
            selectedIcon: const Icon(Icons.route),
            label: context.t('Today'),
          ),
          NavigationDestination(icon: const Icon(Icons.payments_outlined), selectedIcon: const Icon(Icons.payments), label: context.t('Cash')),
          NavigationDestination(icon: const Icon(Icons.history), label: context.t('History')),
          NavigationDestination(icon: const Icon(Icons.person_outline), selectedIcon: const Icon(Icons.person), label: context.t('You')),
        ],
      ),
    );
  }
}

/// The dashboard: the shift, the run at hand with its next stop, and what else is planned.
class TodayPage extends StatelessWidget {
  const TodayPage(this.work, {super.key});
  final Work work;

  @override
  Widget build(BuildContext context) {
    final run = work.current;
    final next = run?.started ?? false ? run!.open.firstOrNull : null;
    final open = work.notices.where((n) => n['status'] == 'refused').length;
    final others = work.runs.where((r) => r.id != run?.id).toList();
    return ScreenPage(
      title: work.company['name'] as String,
      actions: [
        IconButton(
          tooltip: context.t('Messages'),
          onPressed: () => Navigator.push(context, MaterialPageRoute<void>(builder: (_) => const MessagesScreen())),
          icon: Badge(isLabelVisible: open > 0, label: Text('$open'), child: const Icon(Icons.notifications_none)),
        ),
      ],
      children: [
        const SyncLine(),
        if (open > 0)
          Notice(
            context.t('Waiting for your branch: {n}. Something you recorded did not fit any more.', {'n': open}),
            tone: Tone.bad,
            icon: Icons.error_outline,
            action: TextButton(
              onPressed: () => Navigator.push(context, MaterialPageRoute<void>(builder: (_) => const MessagesScreen())),
              child: Text(context.t('Read')),
            ),
          ),
        _Shift(work),
        if (run == null)
          Panel(
            child: Empty(icon: Icons.inbox_outlined, title: context.t('No work yet'), text: context.t('New work appears here by itself.')),
          )
        else ...[
          RunCard(run, big: true),
          if (next != null)
            Panel(
              title: context.t('Next stop'),
              padding: const EdgeInsets.only(top: 4),
              child: StopTile(next, index: run.stops.indexWhere((s) => s.id == next.id) + 1, onTap: () => openStop(context, next.id)),
            ),
        ],
        if (others.isNotEmpty) ...[Padding(padding: const EdgeInsets.fromLTRB(4, 8, 4, 8), child: Heading(context.t('Other runs'))), for (final r in others) RunCard(r)],
      ],
    );
  }
}

class _Shift extends StatelessWidget {
  const _Shift(this.work);
  final Work work;

  @override
  Widget build(BuildContext context) {
    final state = AppScope.of(context);
    final duty = work.duty;
    final next = duty['next'] as List?;
    final (String title, String text) = switch (duty['state']) {
      'available' when state.locationOff => (
        context.t('On shift'),
        context.t('Your branch does not see where you are: the location is off or not allowed. Change it in the settings of the phone.'),
      ),
      'available' => (context.t('On shift'), context.t('Since {time}. Your branch sees where you are.', {'time': clock(context, duty['since'] as String?)})),
      'break' => (context.t('On a break'), context.t('Your position is not recorded now.')),
      'inactive' => (context.t('Not active'), context.t('Ask your branch: your rider profile is switched off.')),
      _ => (
        context.t('Off shift'),
        next == null
            ? context.t('Start your shift to get work.')
            : context.t('Planned: {from} to {to}', {'from': clock(context, next[0] as String, day: true), 'to': clock(context, next[1] as String)}),
      ),
    };
    Future<void> act(String kind, String done) async {
      final place = kind == 'break.start' ? null : await state.device.here();
      final outcome = await state.perform(kind, const {}, place: place);
      if (context.mounted) settled(context, outcome, done);
    }

    return Panel(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Icon(
                work.onBreak ? Icons.coffee_outlined : (work.onDuty ? Icons.radio_button_checked : Icons.radio_button_off),
                color: work.onDuty && !work.onBreak ? toneColors(context, Tone.good).$1 : Theme.of(context).colorScheme.onSurfaceVariant,
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(title, style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w600)),
                    Soft(text),
                  ],
                ),
              ),
            ],
          ),
          if (duty['state'] != 'inactive') ...[
            const SizedBox(height: 14),
            if (!work.onDuty)
              BusyButton(label: context.t('Start shift'), onPressed: () => act('duty.in', context.t('Your shift has started.')))
            else
              Row(
                children: [
                  Expanded(
                    child: BusyButton(
                      outlined: true,
                      label: work.onBreak ? context.t('End break') : context.t('Take a break'),
                      onPressed: () => work.onBreak ? act('break.end', context.t('Welcome back.')) : act('break.start', context.t('Enjoy your break.')),
                    ),
                  ),
                  const SizedBox(width: 10),
                  Expanded(
                    child: BusyButton(outlined: true, label: context.t('End shift'), onPressed: () => act('duty.out', context.t('Your shift has ended.'))),
                  ),
                ],
              ),
          ],
        ],
      ),
    );
  }
}
