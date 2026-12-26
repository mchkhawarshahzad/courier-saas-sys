import 'package:material_ui/material_ui.dart';
import 'package:uuid/uuid.dart';

import '../core/api.dart';
import '../core/app_state.dart';
import '../core/money.dart';
import '../core/picture.dart';
import 'parts.dart';
import 'stop.dart';

/// The money of the day: what the rider holds, how it was collected, and handing it in.
class CashPage extends StatelessWidget {
  const CashPage(this.work, {super.key});
  final Work work;

  @override
  Widget build(BuildContext context) {
    final held = work.held;
    final pay = Money.json(work.cash['pay'] as Map<String, dynamic>);
    final missing = [for (final m in work.cash['missing'] as List) Money.json(m as Map<String, dynamic>)];
    final handed = (work.cash['handed_in'] as List).cast<Map<String, dynamic>>();
    return ScreenPage(
      title: context.t('Cash'),
      children: [
        const SyncLine(),
        if (held.isEmpty)
          Panel(
            child: Empty(icon: Icons.payments_outlined, title: context.t('You hold no money'), text: context.t('What you collect at the door appears here.')),
          ),
        for (final pot in held) _Pot(pot.total, pot.items),
        for (final m in missing.where((m) => !m.isZero))
          Notice(
            context.t('Missing at the last count: {amount}. Your branch decides about it.', {'amount': '\u2066${m.format()}\u2069'}),
            tone: Tone.bad,
            icon: Icons.error_outline,
          ),
        if (handed.isNotEmpty)
          Panel(
            title: context.t('Handed in'),
            child: Column(
              children: [
                for (final (i, h) in handed.indexed) ...[
                  if (i > 0) const Divider(),
                  Padding(
                    padding: const EdgeInsets.symmetric(vertical: 10),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        Wrap(
                          alignment: WrapAlignment.spaceBetween,
                          spacing: 8,
                          runSpacing: 4,
                          children: [
                            Ltr(Money.json(h['amount'] as Map<String, dynamic>).format(), style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 16)),
                            Tag(h['counted'] == true ? context.t('Counted') : context.t('Not counted yet'), tone: h['counted'] == true ? Tone.good : Tone.plain),
                          ],
                        ),
                        Soft('\u2066${h['number']}\u2069 · ${clock(context, h['at'] as String?, day: true)}${h['to'] == null ? '' : ' · ${h['to']}'}'),
                        if (h['difference'] != null)
                          Padding(
                            padding: const EdgeInsets.only(top: 4),
                            child: Soft('${context.t('Difference')}: \u2066${Money.json(h['difference'] as Map<String, dynamic>).format()}\u2069 · ${h['decision']}'),
                          ),
                      ],
                    ),
                  ),
                ],
              ],
            ),
          ),
        Panel(title: context.t('Your pay'), child: Facts([(context.t('Earned and not paid out yet'), pay.format(), true)])),
      ],
    );
  }
}

class _Pot extends StatelessWidget {
  const _Pot(this.total, this.items);
  final Money total;
  final List<Map<String, dynamic>> items;

  @override
  Widget build(BuildContext context) {
    final state = AppScope.of(context);
    final unsent = items.any((i) => i['id'] == null);
    return Panel(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Soft(context.t('You hold')),
          Align(
            alignment: AlignmentDirectional.centerStart,
            child: Ltr(total.format(), style: const TextStyle(fontSize: 30, fontWeight: FontWeight.w700)),
          ),
          const SizedBox(height: 8),
          for (final i in items)
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 6),
              child: Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [Text('\u2066${i['number']}\u2069'), Soft('${kindLabel(context, i['kind'] as String)} · ${clock(context, i['at'] as String?, day: true)}')],
                    ),
                  ),
                  Ltr(Money.of(i['amount'] as String, total.currency, total.digits).format()),
                ],
              ),
            ),
          const SizedBox(height: 10),
          BusyButton(label: context.t('Hand in {amount}', {'amount': '\u2066${total.format()}\u2069'}), onPressed: unsent || state.offline ? null : () => _handIn(context)),
          if (unsent || state.offline) Padding(padding: const EdgeInsets.only(top: 8), child: Soft(context.t('Handing in needs a connection, after everything has been sent.'))),
        ],
      ),
    );
  }

  Future<void> _handIn(BuildContext context) async {
    final state = AppScope.read(context);
    final sure = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text(context.t('Hand in {amount}?', {'amount': '\u2066${total.format()}\u2069'})),
        content: Text(context.t('Give the money to your branch. They count it, and you see here whether it was right.')),
        actions: [
          TextButton(onPressed: () => Navigator.pop(context, false), child: Text(context.t('Back'))),
          FilledButton(onPressed: () => Navigator.pop(context, true), child: Text(context.t('Hand in'))),
        ],
      ),
    );
    if (sure != true || !context.mounted) return;
    // The same id for a second try, so that an answer lost on the way cannot hand the money in twice.
    final ids = [for (final i in items) i['id'] as String];
    final name = 'handin:${ids.join(',')}';
    final operation = await state.store.fact(state.account!, name) ?? const Uuid().v4();
    await state.store.remember(state.account!, name, operation);
    try {
      final text = await state.api!.handIn(operation, total.currency, ids);
      if (context.mounted) say(context, text);
    } on Offline {
      if (context.mounted) say(context, state.t('No connection. Look here again before you try once more.'));
    } on ApiError catch (e) {
      if (context.mounted) say(context, e.message);
    }
    await state.sync?.sync();
  }
}
