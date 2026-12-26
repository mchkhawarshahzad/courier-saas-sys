import 'package:material_ui/material_ui.dart';

import '../core/app_state.dart';
import '../core/device.dart';
import '../core/picture.dart';
import 'parts.dart';
import 'sign_in.dart';
import 'stop.dart';

class SettingsPage extends StatelessWidget {
  const SettingsPage(this.work, {super.key});
  final Work work;

  @override
  Widget build(BuildContext context) {
    final state = AppScope.of(context);
    final r = work.rider;
    final branch = r['branch'] as Map<String, dynamic>?;
    final last = state.sync?.lastSuccess;
    return ScreenPage(
      title: r['name'] as String,
      children: [
        const SyncLine(),
        Panel(
          child: Facts([
            (context.t('Company'), work.company['name'] as String, false),
            if (r['code'] != null) (context.t('Rider number'), r['code'] as String, true),
            (context.t('Email'), r['email'] as String, true),
            if (r['vehicle'] != null) (context.t('Vehicle'), '${r['vehicle']}', false),
          ]),
        ),
        if (branch != null)
          Panel(
            title: context.t('Your branch'),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(branch['name'] as String),
                if (branch['phone'] != null) ...[
                  const SizedBox(height: 10),
                  OutlinedButton.icon(onPressed: () => call(context, branch['phone'] as String), icon: const Icon(Icons.call_outlined), label: Text(context.t('Call'))),
                ],
              ],
            ),
          ),
        Panel(
          padding: EdgeInsets.zero,
          child: Column(
            children: [
              ListTile(leading: const Icon(Icons.language), title: Text(context.t('Language')), trailing: const LanguageMenu()),
              const Divider(),
              ListTile(
                leading: const Icon(Icons.sync),
                title: Text(context.t('Send and load now')),
                subtitle: Text(last == null ? context.t('Not since the app was opened') : context.t('Last time: {time}', {'time': clock(context, last.toIso8601String())})),
                onTap: () => state.sync?.sync(),
              ),
              const Divider(),
              ListTile(
                leading: const Icon(Icons.notifications_none),
                title: Text(context.t('New work')),
                subtitle: Text(PhoneDevice.hasPush ? context.t('Your phone tells you, if you allow it.') : context.t('The app looks for it every minute while it is open.')),
              ),
              const Divider(),
              ListTile(
                leading: const Icon(Icons.my_location),
                title: Text(context.t('Your position')),
                subtitle: Text(context.t('Recorded only during your shift, not in breaks. Your company deletes it after 30 days.')),
              ),
              const Divider(),
              ListTile(
                leading: const Icon(Icons.article_outlined),
                title: Text(context.t('Licences of the software used')),
                onTap: () => showLicensePage(context: context, applicationName: 'Courier Rider', applicationVersion: state.version),
              ),
            ],
          ),
        ),
        const SizedBox(height: 4),
        OutlinedButton.icon(onPressed: () => _signOut(context, state), icon: const Icon(Icons.logout), label: Text(context.t('Sign out'))),
        const SizedBox(height: 12),
        Soft(context.t('Version {version}', {'version': state.version}), align: TextAlign.center),
      ],
    );
  }

  Future<void> _signOut(BuildContext context, AppState state) async {
    final n = state.waiting;
    final sure = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text(context.t('Sign out?')),
        content: Text(
          n > 0 ? context.t('Not sent yet: {n}. It stays on this phone and is sent when you sign in here again.', {'n': n}) : context.t('Your work is removed from this phone.'),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(context, false), child: Text(context.t('Back'))),
          FilledButton(onPressed: () => Navigator.pop(context, true), child: Text(context.t('Sign out'))),
        ],
      ),
    );
    if (sure == true) await state.signOut();
  }
}
