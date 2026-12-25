import 'dart:io';
import 'dart:ui' as ui;

import 'package:flutter/gestures.dart';
import 'package:material_ui/material_ui.dart';

import '../core/app_state.dart';

class SignatureController extends ChangeNotifier {
  final List<List<Offset>> strokes = [];
  Size size = Size.zero;

  bool get isEmpty => strokes.isEmpty;

  void begin(Offset at) {
    strokes.add([at]);
    notifyListeners();
  }

  void extend(Offset at) {
    strokes.last.add(at);
    notifyListeners();
  }

  void clear() {
    strokes.clear();
    notifyListeners();
  }

  /// Black on white, whatever the theme, so that it can be printed.
  Future<String?> save(Directory folder) async {
    if (isEmpty || size.isEmpty) return null;
    const width = 900.0;
    final scale = width / size.width;
    final recorder = ui.PictureRecorder();
    final canvas = Canvas(recorder)..drawColor(Colors.white, BlendMode.src);
    canvas.scale(scale);
    SignaturePainter.draw(canvas, strokes, Colors.black);
    final image = await recorder.endRecording().toImage(width.round(), (size.height * scale).round());
    final data = await image.toByteData(format: ui.ImageByteFormat.png);
    image.dispose();
    final file = File('${folder.path}/signature-${DateTime.now().microsecondsSinceEpoch}.png');
    await file.writeAsBytes(data!.buffer.asUint8List());
    return file.path;
  }
}

class SignaturePad extends StatelessWidget {
  const SignaturePad(this.controller, {super.key});
  final SignatureController controller;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Semantics(
      label: context.t('Sign here with a finger'),
      child: Container(
        height: 190,
        clipBehavior: Clip.antiAlias,
        decoration: BoxDecoration(
          color: scheme.surfaceContainerLowest,
          borderRadius: BorderRadius.circular(12),
          border: Border.all(color: scheme.outline),
        ),
        child: LayoutBuilder(
          builder: (context, box) {
            controller.size = box.biggest;
            return ListenableBuilder(
              listenable: controller,
              builder: (context, _) => Stack(
                children: [
                  if (controller.isEmpty)
                    Center(
                      child: ExcludeSemantics(
                        child: Text(context.t('Sign here'), style: TextStyle(color: scheme.onSurfaceVariant)),
                      ),
                    ),
                  // Takes every touch at once: otherwise the page would scroll with the signature.
                  RawGestureDetector(
                    behavior: HitTestBehavior.opaque,
                    gestures: {EagerGestureRecognizer: GestureRecognizerFactoryWithHandlers<EagerGestureRecognizer>(EagerGestureRecognizer.new, (_) {})},
                    child: Listener(
                      onPointerDown: (e) => controller.begin(e.localPosition),
                      onPointerMove: (e) => controller.extend(e.localPosition),
                      child: CustomPaint(painter: SignaturePainter(controller, scheme.onSurface), size: Size.infinite),
                    ),
                  ),
                  if (!controller.isEmpty)
                    PositionedDirectional(
                      top: 4,
                      end: 4,
                      child: TextButton(onPressed: controller.clear, child: Text(context.t('Clear'))),
                    ),
                ],
              ),
            );
          },
        ),
      ),
    );
  }
}

class SignaturePainter extends CustomPainter {
  SignaturePainter(this.controller, this.color) : super(repaint: controller);
  final SignatureController controller;
  final Color color;

  static void draw(Canvas canvas, List<List<Offset>> strokes, Color color) {
    final paint = Paint()
      ..color = color
      ..strokeWidth = 2.6
      ..strokeCap = StrokeCap.round
      ..strokeJoin = StrokeJoin.round
      ..style = PaintingStyle.stroke;
    for (final stroke in strokes) {
      if (stroke.length == 1) {
        canvas.drawCircle(stroke.first, 1.4, Paint()..color = color);
        continue;
      }
      final path = Path()..moveTo(stroke.first.dx, stroke.first.dy);
      for (final p in stroke.skip(1)) {
        path.lineTo(p.dx, p.dy);
      }
      canvas.drawPath(path, paint);
    }
  }

  @override
  void paint(Canvas canvas, Size size) => draw(canvas, controller.strokes, color);

  @override
  bool shouldRepaint(SignaturePainter old) => old.color != color;
}
