import 'dart:async';

import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';
import 'package:mobile_scanner/mobile_scanner.dart';

import '../core/app_state.dart';
import 'parts.dart';
import 'sign_in.dart' show readCode;

class ScanReply {
  const ScanReply(this.message, {required this.ok, this.finished = false});
  final String message;
  final bool ok;

  /// Nothing is left to scan, so the page closes.
  final bool finished;
}

/// The camera, and a field for codes that cannot be read. Stays open until all parcels are scanned.
class ScannerScreen extends StatefulWidget {
  const ScannerScreen({required this.title, required this.onCode, this.manual = true, this.raw = false, super.key});
  final String title;
  final Future<ScanReply> Function(String code) onCode;
  final bool manual;
  final bool raw;

  @override
  State<ScannerScreen> createState() => _ScannerScreenState();
}

class _ScannerScreenState extends State<ScannerScreen> {
  final _camera = MobileScannerController(detectionTimeoutMs: 400);
  final _typed = TextEditingController();
  ScanReply? _last;
  String? _lastCode;
  DateTime _lastAt = DateTime(0);
  bool _busy = false;

  @override
  void dispose() {
    unawaited(_camera.dispose());
    _typed.dispose();
    super.dispose();
  }

  Future<void> _take(String raw, {bool typed = false}) async {
    final code = readCode(raw, asIs: widget.raw);
    if (code.isEmpty || _busy) return;
    // The camera sees the same label many times a second.
    if (!typed && code == _lastCode && DateTime.now().difference(_lastAt).inSeconds < 3) return;
    _busy = true;
    final reply = await widget.onCode(code);
    _busy = false;
    _lastCode = code;
    _lastAt = DateTime.now();
    if (!mounted) return;
    unawaited(reply.ok ? HapticFeedback.mediumImpact() : HapticFeedback.vibrate());
    setState(() => _last = reply);
    if (reply.ok) _typed.clear();
    if (reply.finished) Navigator.pop(context, true);
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: Text(widget.title),
      actions: [IconButton(tooltip: context.t('Torch'), onPressed: _camera.toggleTorch, icon: const Icon(Icons.flashlight_on_outlined))],
    ),
    body: SafeArea(
      child: Column(
        children: [
          Expanded(
            child: MobileScanner(
              controller: _camera,
              onDetect: (capture) {
                final value = capture.barcodes.map((b) => b.rawValue).whereType<String>().firstOrNull;
                if (value != null) _take(value);
              },
              errorBuilder: (context, error) => Center(
                child: Padding(
                  padding: const EdgeInsets.all(24),
                  child: Soft(
                    error.errorCode == MobileScannerErrorCode.permissionDenied
                        ? context.t('The app may not use the camera. Allow it in the settings of the phone, or type the number.')
                        : context.t('The camera does not start. Type the number instead.'),
                    align: TextAlign.center,
                  ),
                ),
              ),
            ),
          ),
          Padding(
            padding: const EdgeInsets.all(14),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (_last != null && _last!.message.isNotEmpty)
                  Semantics(
                    liveRegion: true,
                    child: Notice(_last!.message, tone: _last!.ok ? Tone.good : Tone.bad, icon: _last!.ok ? Icons.check_circle_outline : Icons.error_outline),
                  ),
                if (widget.manual)
                  Row(
                    children: [
                      Expanded(
                        child: TextField(
                          controller: _typed,
                          textCapitalization: TextCapitalization.characters,
                          autocorrect: false,
                          textDirection: TextDirection.ltr,
                          decoration: InputDecoration(labelText: context.t('Or type the number')),
                          onSubmitted: (v) => _take(v, typed: true),
                        ),
                      ),
                      const SizedBox(width: 10),
                      FilledButton(onPressed: () => _take(_typed.text, typed: true), child: Text(context.t('Add'))),
                    ],
                  ),
              ],
            ),
          ),
        ],
      ),
    ),
  );
}
