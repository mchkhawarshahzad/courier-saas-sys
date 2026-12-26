import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:rider_app/src/ui/theme.dart';

double contrast(Color a, Color b) {
  final (x, y) = (a.computeLuminance(), b.computeLuminance());
  return ((x > y ? x : y) + .05) / ((x > y ? y : x) + .05);
}

void main() {
  test('every pair of colours can be read, whatever colour the company chose', () {
    for (final brand in ['#0F4C5C', '#FFE600', '#FFFFFF', '#000000', '#E4002B', '#7CFC00', '#7A1F3D', '#1E90FF']) {
      for (final brightness in Brightness.values) {
        final theme = appTheme(brightness, brand: hexColor(brand)!);
        final c = theme.colorScheme;
        final t = theme.extension<Tones>()!;
        for (final (name, ink, back) in [
          ('button', c.onPrimary, c.primary),
          ('link', c.primary, c.surface),
          ('link on a panel', c.primary, c.surfaceContainerLowest),
          ('text', c.onSurface, c.surface),
          ('soft text', c.onSurfaceVariant, c.surface),
          ('soft text on a panel', c.onSurfaceVariant, c.surfaceContainerLowest),
          ('tag', c.onSurfaceVariant, Color.alphaBlend(c.outlineVariant.withValues(alpha: .5), c.surfaceContainerLowest)),
          ('error', c.error, c.surface),
          ('good', t.good, t.goodBack),
          ('care', t.care, t.careBack),
          ('bad', t.bad, t.badBack),
        ]) {
          expect(contrast(ink, back), greaterThanOrEqualTo(4.5), reason: '$name, $brand, ${brightness.name}');
        }
      }
    }
  });
}
