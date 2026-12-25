import 'dart:async';
import 'dart:io';

import 'package:image_picker/image_picker.dart';
import 'package:material_ui/material_ui.dart';

import '../core/app_state.dart';
import '../core/device.dart';
import '../core/money.dart';
import '../core/picture.dart';
import 'parts.dart';
import 'signature.dart';
import 'stop.dart';

/// Hands a parcel over at the door, or back to the sender. Asks for exactly the proofs the company wants.
class DeliverScreen extends StatefulWidget {
  const DeliverScreen(this.stop, {super.key});
  final String stop;

  @override
  State<DeliverScreen> createState() => _DeliverScreenState();
}

class _DeliverScreenState extends State<DeliverScreen> {
  final _signature = SignatureController();
  final _recipient = TextEditingController();
  final _amount = TextEditingController();
  final _code = TextEditingController();
  final _note = TextEditingController();
  final _scroll = ScrollController();
  final Map<String, String> _errors = {};
  String _relation = 'self';
  String? _photo;
  Set<String>? _pieces;
  Place? _place;
  bool _looking = true;

  @override
  void initState() {
    super.initState();
    unawaited(_recover());
    WidgetsBinding.instance.addPostFrameCallback((_) {
      _recipient.text = AppScope.read(context).work?.stop(widget.stop)?.name ?? '';
      unawaited(_find());
    });
  }

  @override
  void dispose() {
    for (final c in [_recipient, _amount, _code, _note]) {
      c.dispose();
    }
    _signature.dispose();
    _scroll.dispose();
    super.dispose();
  }

  Future<void> _find() async {
    if (mounted) setState(() => _looking = true);
    final place = await AppScope.read(context).device.here();
    if (mounted) setState(() => (_place = place, _looking = false));
  }

  /// Android may close the app while the camera is open and gives the photo back afterwards.
  Future<void> _recover() async {
    if (!Platform.isAndroid) return;
    final lost = await ImagePicker().retrieveLostData();
    if (lost.file != null && mounted) setState(() => _photo = lost.file!.path);
  }

  Future<void> _takePhoto() async {
    final state = AppScope.read(context);
    try {
      final file = await ImagePicker().pickImage(source: ImageSource.camera, maxWidth: 1600, maxHeight: 1600, imageQuality: 80);
      if (file != null && mounted) setState(() => (_photo = file.path, _errors.remove('photo')));
    } on Exception {
      if (mounted) say(context, state.t('The camera does not start. Allow it in the settings of the phone.'));
    }
  }

  bool _check(AppState state, Stop stop) {
    final work = state.work!;
    final back = stop.kind == 'return';
    final due = stop.due;
    _errors.clear();
    if (_recipient.text.trim().isEmpty) _errors['recipient'] = state.t('Who took the parcel?');
    if (_pieces != null && _pieces!.isEmpty) _errors['pieces'] = state.t('Choose at least one piece, or go back and record that nothing was taken.');
    if (due != null) {
      final typed = Money.tryOf(_amount.text, due.total.currency, due.total.digits);
      final part = _pieces != null && _pieces!.length < _here(stop).length;
      if (typed == null || typed.isNegative) {
        _errors['amount'] = state.t('Enter the amount you were given.');
      } else if (!part && typed.compareTo(due.total) != 0) {
        _errors['amount'] = state.t('It has to be exactly {amount}.', {'amount': '\u2066${due.total.format()}\u2069'});
      } else if (part && (typed.compareTo(due.least) < 0 || typed.compareTo(due.total) > 0)) {
        _errors['amount'] = state.t('Between {least} and {total}.', {'least': '\u2066${due.least.format()}\u2069', 'total': '\u2066${due.total.format()}\u2069'});
      }
    }
    if (work.needsCode && !back && _code.text.trim().isEmpty) _errors['code'] = state.t('Ask the receiver for the code.');
    if (work.needsSignature && _signature.isEmpty) _errors['signature'] = state.t('The receiver has to sign.');
    if (work.needsPhoto && _photo == null) _errors['photo'] = state.t('Take a photo.');
    if (work.needsPosition && _place == null) _errors['position'] = state.t('Your position is needed. Switch on the location and try again.');
    return _errors.isEmpty;
  }

  static List<Map<String, dynamic>> _here(Stop stop) => stop.pieces.where((p) => p['at'] != 'lost').toList();

  Future<void> _save() async {
    final state = AppScope.read(context);
    final stop = state.work?.stop(widget.stop);
    if (stop == null || !stop.isOpen) return Navigator.pop(context);
    if (!_check(state, stop)) {
      setState(() {});
      say(context, _errors.values.first);
      return;
    }
    final due = stop.due;
    final temp = Directory.systemTemp;
    final signature = await _signature.save(temp);
    final outcome = await state.perform(
      'stop.deliver',
      {
        'stop': stop.id,
        'recipient': _recipient.text.trim(),
        'relation': _relation,
        'note': _note.text.trim().isEmpty ? null : _note.text.trim(),
        'code': _code.text.trim().isEmpty ? null : plainDigits(_code.text.trim()),
        'collected': due == null ? null : Money.of(_amount.text, due.total.currency, due.total.digits).amount,
        'pieces': _pieces != null && _pieces!.length < _here(stop).length ? _pieces!.toList() : null,
      },
      files: {'signature': ?signature, 'photo': ?_photo},
      place: _place,
    );
    if (signature != null) unawaited(File(signature).delete());
    if (mounted && settled(context, outcome, state.t('Saved. Thank you.'))) {
      Navigator.of(context)
        ..pop()
        ..pop();
    }
  }

  Widget _gap(Widget child) => Padding(padding: const EdgeInsets.only(bottom: 16), child: child);

  @override
  Widget build(BuildContext context) {
    final state = AppScope.of(context);
    final work = state.work;
    final stop = work?.stop(widget.stop);
    if (work == null || stop == null) {
      return ScreenPage(
        title: context.t('Hand over'),
        children: [Empty(icon: Icons.search_off, title: context.t('This stop is not yours any more'), text: context.t('Your branch has changed the work.'))],
      );
    }
    final back = stop.kind == 'return';
    final due = stop.due;
    final here = _here(stop);
    final part = _pieces != null && _pieces!.length < here.length;
    String need(String label, bool needed) => needed ? label : context.t('{label} (optional)', {'label': label});
    return Scaffold(
      appBar: AppBar(title: Text(back ? context.t('Hand back') : context.t('Hand over'))),
      bottomNavigationBar: SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(14, 8, 14, 12),
          child: BusyButton(icon: Icons.check, label: back ? context.t('Save return') : context.t('Save delivery'), onPressed: _save),
        ),
      ),
      body: SafeArea(
        child: SingleChildScrollView(
          controller: _scroll,
          padding: const EdgeInsets.fromLTRB(14, 8, 14, 24),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (due != null) ...[
                Notice(
                  part
                      ? context.t('Collect between {least} and {total}, for what is taken.', {
                          'least': '\u2066${due.least.format()}\u2069',
                          'total': '\u2066${due.total.format()}\u2069',
                        })
                      : context.t('Collect {amount}', {'amount': '\u2066${due.total.format()}\u2069'}),
                  icon: Icons.payments_outlined,
                ),
                _gap(
                  TextField(
                    controller: _amount,
                    keyboardType: const TextInputType.numberWithOptions(decimal: true),
                    textDirection: TextDirection.ltr,
                    decoration: InputDecoration(
                      labelText: context.t('Amount you were given'),
                      prefixText: '${due.total.currency} ',
                      errorText: _errors['amount'],
                      errorMaxLines: 3,
                    ),
                  ),
                ),
              ],
              _gap(
                TextField(
                  controller: _recipient,
                  maxLength: 120,
                  textCapitalization: TextCapitalization.words,
                  decoration: InputDecoration(labelText: context.t('Handed to'), counterText: '', errorText: _errors['recipient']),
                ),
              ),
              _gap(
                DropdownButtonFormField<String>(
                  initialValue: _relation,
                  isExpanded: true,
                  decoration: InputDecoration(labelText: context.t('Who is that?')),
                  onChanged: (v) => _relation = v!,
                  items: [for (final e in work.relations.entries) DropdownMenuItem(value: e.key, child: Text(e.key == 'self' && back ? context.t('The sender') : e.value))],
                ),
              ),
              if (work.needsCode && !back) ...[
                TextField(
                  controller: _code,
                  keyboardType: TextInputType.number,
                  textDirection: TextDirection.ltr,
                  maxLength: 12,
                  decoration: InputDecoration(
                    labelText: context.t('Delivery code'),
                    counterText: '',
                    errorText: _errors['code'],
                    helperText: context.t('The receiver got it by email, or can ask your company for it.'),
                    helperMaxLines: 3,
                  ),
                ),
                Align(
                  alignment: AlignmentDirectional.centerStart,
                  child: TextButton(onPressed: stop.json['code_by_email'] == true ? () => sendCode(context, stop.id) : null, child: Text(context.t('Send a new code'))),
                ),
                const SizedBox(height: 8),
              ],
              if (here.length > 1 && !back)
                Panel(
                  padding: EdgeInsets.zero,
                  child: Column(
                    children: [
                      SwitchListTile(
                        title: Text(context.t('Not all pieces are taken')),
                        value: _pieces != null,
                        onChanged: (v) => setState(() => _pieces = v ? {for (final p in here) p['code'] as String} : null),
                      ),
                      if (_pieces != null) ...[
                        Padding(
                          padding: const EdgeInsets.symmetric(horizontal: 16),
                          child: Soft(context.t('Tick what the receiver takes. The other pieces become a return with their own number.')),
                        ),
                        for (final p in here)
                          CheckboxListTile(
                            title: Ltr(p['code'] as String),
                            value: _pieces!.contains(p['code']),
                            onChanged: (v) => setState(() => v! ? _pieces!.add(p['code'] as String) : _pieces!.remove(p['code'])),
                          ),
                        if (_errors['pieces'] != null) Padding(padding: const EdgeInsets.all(12), child: _ErrorText(_errors['pieces']!)),
                      ],
                    ],
                  ),
                ),
              Heading(need(context.t('Signature'), work.needsSignature)),
              const SizedBox(height: 8),
              SignaturePad(_signature),
              if (_errors['signature'] != null) _ErrorText(_errors['signature']!),
              const SizedBox(height: 18),
              Heading(need(context.t('Photo'), work.needsPhoto)),
              const SizedBox(height: 8),
              if (_photo != null)
                Padding(
                  padding: const EdgeInsets.only(bottom: 8),
                  child: ClipRRect(
                    borderRadius: BorderRadius.circular(12),
                    child: Image.file(File(_photo!), height: 180, fit: BoxFit.cover, semanticLabel: context.t('Photo'), errorBuilder: (_, _, _) => const SizedBox.shrink()),
                  ),
                ),
              OutlinedButton.icon(
                onPressed: _takePhoto,
                icon: const Icon(Icons.photo_camera_outlined),
                label: Text(_photo == null ? context.t('Take a photo') : context.t('Take another photo')),
              ),
              if (_errors['photo'] != null) _ErrorText(_errors['photo']!),
              const SizedBox(height: 18),
              _gap(
                TextField(
                  controller: _note,
                  maxLength: 500,
                  maxLines: null,
                  decoration: InputDecoration(labelText: context.t('Note (optional)')),
                ),
              ),
              Row(
                children: [
                  Icon(_place != null ? Icons.my_location : Icons.location_disabled, size: 20, color: Theme.of(context).colorScheme.onSurfaceVariant),
                  const SizedBox(width: 8),
                  Expanded(
                    child: Soft(_looking ? context.t('Finding your position…') : (_place != null ? context.t('Your position is saved with it.') : context.t('No position.'))),
                  ),
                  if (!_looking && _place == null) TextButton(onPressed: _find, child: Text(context.t('Try again'))),
                ],
              ),
              if (_errors['position'] != null) _ErrorText(_errors['position']!),
            ],
          ),
        ),
      ),
    );
  }
}

class _ErrorText extends StatelessWidget {
  const _ErrorText(this.text);
  final String text;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(top: 6),
    child: Text(text, style: TextStyle(color: Theme.of(context).colorScheme.error)),
  );
}
