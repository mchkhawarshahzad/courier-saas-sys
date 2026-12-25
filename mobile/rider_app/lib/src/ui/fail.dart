import 'package:intl/intl.dart' as intl;
import 'package:material_ui/material_ui.dart';

import '../core/app_state.dart';
import 'parts.dart';

/// Why a stop did not work out, and for deliveries when the receiver wants it instead.
class FailScreen extends StatefulWidget {
  const FailScreen(this.stop, {super.key});
  final String stop;

  @override
  State<FailScreen> createState() => _FailScreenState();
}

class _FailScreenState extends State<FailScreen> {
  final _note = TextEditingController();
  String? _reason;
  DateTime? _day;
  String? _window;
  String? _error;

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  Future<void> _save() async {
    final state = AppScope.read(context);
    if (_reason == null) return setState(() => _error = state.t('Choose a reason.'));
    final other = _reason == 'other_day';
    final outcome = await state.perform('stop.fail', {
      'stop': widget.stop,
      'reason': _reason,
      'note': _note.text.trim().isEmpty ? null : _note.text.trim(),
      'wanted_date': other && _day != null ? intl.DateFormat('yyyy-MM-dd', 'en').format(_day!) : null,
      'wanted_window': other ? _window : null,
    }, place: await state.device.here());
    if (mounted && settled(context, outcome, state.t('Saved.'))) {
      Navigator.of(context)
        ..pop()
        ..pop();
    }
  }

  @override
  Widget build(BuildContext context) {
    final state = AppScope.of(context);
    final work = state.work;
    final stop = work?.stop(widget.stop);
    if (work == null || stop == null) {
      return ScreenPage(
        title: context.t('Stop'),
        children: [Empty(icon: Icons.search_off, title: context.t('This stop is not yours any more'), text: context.t('Your branch has changed the work.'))],
      );
    }
    final today = DateTime.parse(work.company['today'] as String);
    return ScreenPage(
      title: stop.kind == 'pickup' ? context.t('Pickup not possible') : context.t('Could not hand over'),
      bottom: BusyButton(label: context.t('Save'), onPressed: _save),
      children: [
        Text(stop.name, style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w600)),
        const SizedBox(height: 10),
        if (_error != null && _reason == null) Notice(_error!, tone: Tone.bad, icon: Icons.error_outline),
        Panel(
          padding: const EdgeInsets.symmetric(vertical: 4),
          child: RadioGroup<String>(
            groupValue: _reason,
            onChanged: (v) => setState(() => _reason = v),
            child: Column(
              children: [for (final e in work.reasons(stop.kind).entries) RadioListTile<String>(value: e.key, title: Text(e.value))],
            ),
          ),
        ),
        if (_reason == 'other_day' && stop.kind == 'delivery')
          Panel(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                OutlinedButton.icon(
                  icon: const Icon(Icons.event_outlined),
                  label: Text(_day == null ? context.t('Day the receiver wants (optional)') : longDay(state.locale, _day!)),
                  onPressed: () async {
                    final day = await showDatePicker(
                      context: context,
                      firstDate: today,
                      lastDate: today.add(const Duration(days: 60)),
                      initialDate: _day ?? today.add(const Duration(days: 1)),
                    );
                    if (day != null && mounted) setState(() => _day = day);
                  },
                ),
                const SizedBox(height: 14),
                DropdownButtonFormField<String?>(
                  initialValue: _window,
                  isExpanded: true,
                  decoration: InputDecoration(labelText: context.t('Time')),
                  onChanged: (v) => _window = v,
                  items: [
                    DropdownMenuItem(child: Text(context.t('Any time'))),
                    for (final w in work.windows) DropdownMenuItem(value: w, child: Ltr(w)),
                  ],
                ),
              ],
            ),
          ),
        TextField(
          controller: _note,
          maxLength: 300,
          maxLines: null,
          decoration: InputDecoration(labelText: context.t('Note (optional)')),
        ),
      ],
    );
  }
}
