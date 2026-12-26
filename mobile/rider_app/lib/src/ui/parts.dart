import 'dart:io';

import 'package:intl/intl.dart' as intl;
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../core/app_state.dart';
import '../core/money.dart';
import '../core/picture.dart';
import '../core/sync.dart';
import 'theme.dart';

enum Tone { plain, good, care, bad }

class Panel extends StatelessWidget {
  const Panel({required this.child, this.title, this.trailing, this.padding = const EdgeInsets.all(16), super.key});
  final String? title;
  final Widget? trailing;
  final Widget child;
  final EdgeInsets padding;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Container(
      margin: const EdgeInsets.only(bottom: 12),
      clipBehavior: Clip.antiAlias,
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: scheme.outlineVariant),
      ),
      child: Material(
        type: MaterialType.transparency,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (title != null)
              Padding(
                padding: const EdgeInsetsDirectional.fromSTEB(16, 12, 8, 0),
                child: Row(
                  children: [
                    Expanded(child: Heading(title!)),
                    ?trailing,
                  ],
                ),
              ),
            Padding(padding: padding, child: child),
          ],
        ),
      ),
    );
  }
}

class Heading extends StatelessWidget {
  const Heading(this.text, {super.key});
  final String text;

  @override
  Widget build(BuildContext context) => Semantics(
    header: true,
    child: Text(text, style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w600)),
  );
}

class Soft extends StatelessWidget {
  const Soft(this.text, {this.align, super.key});
  final String text;
  final TextAlign? align;

  @override
  Widget build(BuildContext context) => Text(
    text,
    textAlign: align,
    style: TextStyle(fontSize: 14.5, height: 1.35, color: Theme.of(context).colorScheme.onSurfaceVariant),
  );
}

/// Numbers, codes, amounts and phone numbers read left to right in every language.
class Ltr extends StatelessWidget {
  const Ltr(this.text, {this.style, super.key});
  final String text;
  final TextStyle? style;

  @override
  Widget build(BuildContext context) => Text(
    text,
    textDirection: TextDirection.ltr,
    style: const TextStyle(fontFeatures: [FontFeature.tabularFigures()]).merge(style),
  );
}

class Tag extends StatelessWidget {
  const Tag(this.text, {this.tone = Tone.plain, super.key});
  final String text;
  final Tone tone;

  @override
  Widget build(BuildContext context) {
    final (ink, back) = toneColors(context, tone);
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 3),
      decoration: BoxDecoration(color: back, borderRadius: BorderRadius.circular(6)),
      child: Text(
        text,
        style: TextStyle(fontSize: 13, fontWeight: FontWeight.w600, color: ink),
      ),
    );
  }
}

(Color, Color) toneColors(BuildContext context, Tone tone) {
  final tones = Tones.of(context);
  final scheme = Theme.of(context).colorScheme;
  return switch (tone) {
    Tone.good => (tones.good, tones.goodBack),
    Tone.care => (tones.care, tones.careBack),
    Tone.bad => (tones.bad, tones.badBack),
    Tone.plain => (scheme.onSurfaceVariant, scheme.outlineVariant.withValues(alpha: .5)),
  };
}

class Notice extends StatelessWidget {
  const Notice(this.text, {this.tone = Tone.care, this.icon = Icons.info_outline, this.action, super.key});
  final String text;
  final Tone tone;
  final IconData icon;
  final Widget? action;

  @override
  Widget build(BuildContext context) {
    final (ink, back) = toneColors(context, tone);
    final large = MediaQuery.textScalerOf(context).scale(10) > 14;
    final line = Row(
      children: [
        Icon(icon, color: ink, size: 22),
        const SizedBox(width: 12),
        Expanded(
          child: Text(text, style: TextStyle(color: tone == Tone.plain ? null : ink, fontSize: 15, height: 1.35)),
        ),
      ],
    );
    final button = action == null
        ? null
        : TextButtonTheme(
            data: TextButtonThemeData(
              style: TextButton.styleFrom(
                foregroundColor: ink,
                minimumSize: const Size(48, 48),
                textStyle: Theme.of(context).textTheme.bodyLarge!.copyWith(fontSize: 16, fontWeight: FontWeight.w700),
              ),
            ),
            child: IconButtonTheme(
              data: IconButtonThemeData(style: IconButton.styleFrom(foregroundColor: ink)),
              child: action!,
            ),
          );
    return Container(
      margin: const EdgeInsets.only(bottom: 12),
      padding: const EdgeInsetsDirectional.fromSTEB(14, 12, 12, 12),
      decoration: BoxDecoration(color: back, borderRadius: BorderRadius.circular(12)),
      child: large
          ? Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [line, ?button])
          : Row(
              children: [
                Expanded(child: line),
                ?button,
              ],
            ),
    );
  }
}

class Empty extends StatelessWidget {
  const Empty({required this.icon, required this.title, required this.text, super.key});
  final IconData icon;
  final String title;
  final String text;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 28, horizontal: 12),
    child: Column(
      children: [
        Icon(icon, size: 40, color: Theme.of(context).colorScheme.onSurfaceVariant),
        const SizedBox(height: 12),
        Text(
          title,
          textAlign: TextAlign.center,
          style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w600),
        ),
        const SizedBox(height: 4),
        Soft(text, align: TextAlign.center),
      ],
    ),
  );
}

/// One line under the title: what has not been sent yet, and what stands in the way.
class SyncLine extends StatelessWidget {
  const SyncLine({super.key});

  @override
  Widget build(BuildContext context) {
    final state = AppScope.of(context);
    final n = state.waiting;
    final (String text, Tone tone, IconData icon)? line = switch (state.trouble) {
      Trouble.offline => (
        n == 0 ? context.t('No connection. You can go on working.') : context.t('No connection. Saved on this phone: {n}', {'n': n}),
        Tone.care,
        Icons.cloud_off_outlined,
      ),
      Trouble.server => (context.t('The server does not take this in at the moment. Saved on this phone: {n}', {'n': n}), Tone.care, Icons.sync_problem),
      Trouble.update || Trouble.plan || Trouble.closed => (state.sync!.message ?? '', Tone.bad, Icons.error_outline),
      _ => n > 0 ? (context.t('Sending: {n}', {'n': n}), Tone.plain, Icons.sync) : null,
    };
    if (line == null) return const SizedBox.shrink();
    return Semantics(
      liveRegion: true,
      child: Notice(
        line.$1,
        tone: line.$2,
        icon: line.$3,
        action: state.trouble == Trouble.offline || state.trouble == Trouble.server
            ? IconButton(tooltip: context.t('Try now'), onPressed: () => state.sync?.sync(), icon: const Icon(Icons.refresh))
            : null,
      ),
    );
  }
}

/// A page that can be pulled down to ask for new work.
class ScreenPage extends StatelessWidget {
  const ScreenPage({required this.children, this.title, this.actions, this.bottom, super.key});
  final String? title;
  final List<Widget>? actions;
  final List<Widget> children;
  final Widget? bottom;

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: title == null ? null : AppBar(title: Text(title!), actions: actions),
    body: SafeArea(
      top: title == null,
      child: RefreshIndicator(
        onRefresh: () async => AppScope.read(context).sync?.sync(),
        child: ListView(padding: const EdgeInsets.fromLTRB(14, 8, 14, 24), physics: const AlwaysScrollableScrollPhysics(), children: children),
      ),
    ),
    bottomNavigationBar: bottom == null
        ? null
        : SafeArea(
            child: Padding(padding: const EdgeInsets.fromLTRB(14, 8, 14, 12), child: bottom),
          ),
  );
}

class StopTile extends StatelessWidget {
  const StopTile(this.stop, {required this.onTap, this.index, super.key});
  final Stop stop;
  final int? index;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final due = stop.due;
    return InkWell(
      onTap: onTap,
      child: Padding(
        padding: const EdgeInsetsDirectional.fromSTEB(16, 12, 12, 12),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            if (index != null)
              Container(
                width: 30,
                height: 30,
                alignment: Alignment.center,
                margin: const EdgeInsetsDirectional.only(end: 12),
                decoration: BoxDecoration(
                  shape: BoxShape.circle,
                  color: stop.kind == 'delivery' ? scheme.primary : null,
                  border: Border.all(color: scheme.primary, width: 2),
                ),
                child: Text(
                  '$index',
                  textScaler: TextScaler.noScaling,
                  style: TextStyle(fontWeight: FontWeight.w700, color: stop.kind == 'delivery' ? scheme.onPrimary : scheme.primary),
                ),
              ),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(stop.name, style: const TextStyle(fontSize: 16.5, fontWeight: FontWeight.w600)),
                  const SizedBox(height: 2),
                  Soft(own(stop.lines.join(', '))),
                  const SizedBox(height: 6),
                  Wrap(
                    spacing: 6,
                    runSpacing: 6,
                    crossAxisAlignment: WrapCrossAlignment.center,
                    children: [
                      if (stop.isOpen) ...[
                        Tag(kindLabel(context, stop.kind)),
                        if (due != null) Tag(due.total.format(), tone: Tone.care),
                        if (stop.json['arrives_at'] != null)
                          Tag(clock(context, stop.json['arrives_at'] as String), tone: stop.json['late'] == true ? Tone.bad : Tone.plain),
                        if (stop.json['window'] != null) Tag(stop.json['window'] as String),
                        if (stop.json['priority'] == true) Tag(context.t('Priority'), tone: Tone.bad),
                        if (stop.kind != 'pickup' && stop.status == 'assigned') Tag(context.t('Not scanned yet')),
                      ] else
                        ResultTag(stop),
                    ],
                  ),
                ],
              ),
            ),
            Icon(Icons.chevron_right, color: scheme.onSurfaceVariant),
          ],
        ),
      ),
    );
  }
}

class ResultTag extends StatelessWidget {
  const ResultTag(this.stop, {super.key});
  final Stop stop;

  @override
  Widget build(BuildContext context) {
    final waits = AppScope.of(context).work?.pending.contains(stop.id) ?? false;
    final outcome = stop.result?['outcome'];
    return Wrap(
      spacing: 6,
      runSpacing: 6,
      children: [
        Tag(outcomeLabel(context, outcome as String?, stop.kind), tone: outcome == 'failed' ? Tone.bad : (outcome == 'part' ? Tone.care : Tone.good)),
        if (waits) Tag(context.t('Not sent yet'), tone: Tone.care),
      ],
    );
  }
}

String kindLabel(BuildContext context, String kind) => switch (kind) {
  'pickup' => context.t('Pickup'),
  'return' => context.t('Return to sender'),
  _ => context.t('Delivery'),
};

String outcomeLabel(BuildContext context, String? outcome, String kind) => switch (outcome) {
  'failed' => context.t('Not done'),
  'part' => context.t('Part delivered'),
  _ => kind == 'pickup' ? context.t('Collected') : (kind == 'return' ? context.t('Returned') : context.t('Delivered')),
};

String clock(BuildContext context, String? iso, {bool day = false}) {
  if (iso == null) return '–';
  final at = DateTime.parse(iso).toLocal();
  final locale = AppScope.of(context).locale;
  return plainDigits(intl.DateFormat(day ? 'E d MMM, HH:mm' : 'HH:mm', locale).format(at));
}

String dayLabel(BuildContext context, String date) {
  final state = AppScope.of(context);
  if (state.work?.company['today'] == date) return context.t('Today');
  return longDay(state.locale, DateTime.parse(date));
}

/// With the same digits as all other numbers of the app.
String longDay(String locale, DateTime day) => plainDigits(intl.DateFormat('EEEE d MMMM', locale).format(day));

/// Names and addresses keep their own direction inside a text of the other one.
String own(String text) => '\u2068$text\u2069';

void say(BuildContext context, String text) => ScaffoldMessenger.of(context)
  ..hideCurrentSnackBar()
  ..showSnackBar(SnackBar(content: Text(text)));

Future<void> call(BuildContext context, String phone) => _open(context, Uri(scheme: 'tel', path: phone.replaceAll(RegExp(r'[^+\d]'), '')));

/// Opens the navigation app of the phone, with the position if the server knows it and the address otherwise.
Future<void> navigate(BuildContext context, Stop stop) {
  final at = stop.position;
  final to = at == null ? stop.lines.join(', ') : '${at.latitude},${at.longitude}';
  return _open(
    context,
    Platform.isIOS ? Uri.https('maps.apple.com', '/', {'daddr': to}) : Uri.parse('google.navigation:q=${Uri.encodeComponent(to)}'),
    Uri.https('www.openstreetmap.org', '/directions', {'to': to}),
  );
}

Future<void> openWeb(BuildContext context, String url) => _open(context, Uri.parse(url));

Future<void> _open(BuildContext context, Uri uri, [Uri? other]) async {
  for (final target in [uri, ?other]) {
    try {
      if (await launchUrl(target, mode: LaunchMode.externalApplication)) return;
    } on Exception {
      // No app for this kind of address: the next one is a web page.
    }
  }
  if (context.mounted) say(context, context.t('No app on this phone can open this.'));
}

/// Tells the rider what became of an action. Returns false when it has to be put right.
bool settled(BuildContext context, Outcome outcome, String done) {
  switch (outcome) {
    case Refused(:final message):
      showDialog<void>(
        context: context,
        builder: (context) => AlertDialog(
          title: Text(context.t('Not saved')),
          content: Text(message),
          actions: [FilledButton(onPressed: () => Navigator.pop(context), child: Text(context.t('OK')))],
        ),
      );
      return false;
    case Kept():
      say(context, context.t('Saved on this phone. It is sent when there is a connection.'));
    case Recorded():
      say(context, done);
  }
  return true;
}

/// A button that works once until its work is done, so a second tap does nothing.
class BusyButton extends StatefulWidget {
  const BusyButton({required this.label, required this.onPressed, this.icon, this.outlined = false, super.key});
  final String label;
  final IconData? icon;
  final bool outlined;
  final Future<void> Function()? onPressed;

  @override
  State<BusyButton> createState() => _BusyButtonState();
}

class _BusyButtonState extends State<BusyButton> {
  bool _busy = false;

  Future<void> _run() async {
    setState(() => _busy = true);
    try {
      await widget.onPressed!();
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final onPressed = _busy || widget.onPressed == null ? null : _run;
    final icon = _busy ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2.5)) : (widget.icon == null ? null : Icon(widget.icon));
    final label = Text(widget.label, textAlign: TextAlign.center);
    return widget.outlined ? OutlinedButton.icon(onPressed: onPressed, icon: icon, label: label) : FilledButton.icon(onPressed: onPressed, icon: icon, label: label);
  }
}
