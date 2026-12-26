import 'package:flutter/foundation.dart';
import 'package:material_ui/material_ui.dart';

/// Read outdoors, with one hand, sometimes with gloves: strong contrast, large targets, few colours.
/// Colour says one thing at a time: the company's own for what to do next, amber for money and care, red for "not done".
ThemeData appTheme(Brightness brightness, {Color brand = const Color(0xFF0F4C5C)}) {
  final dark = brightness == Brightness.dark;
  final primary = readable(brand, dark: dark);
  final scheme = ColorScheme.fromSeed(seedColor: brand, brightness: brightness).copyWith(
    primary: primary,
    onPrimary: dark ? const Color(0xFF10181C) : Colors.white,
    surface: dark ? const Color(0xFF10181C) : const Color(0xFFF3F6F7),
    surfaceContainerLowest: dark ? const Color(0xFF18242A) : Colors.white,
    surfaceContainer: dark ? const Color(0xFF18242A) : Colors.white,
    onSurface: dark ? const Color(0xFFE8EEF0) : const Color(0xFF14232A),
    onSurfaceVariant: dark ? const Color(0xFFA9B8BE) : const Color(0xFF4B5C64),
    outlineVariant: dark ? const Color(0xFF2B3A41) : const Color(0xFFD5DEE2),
    error: dark ? const Color(0xFFFFB4A8) : const Color(0xFFB3261E),
  );
  final shape = RoundedRectangleBorder(borderRadius: BorderRadius.circular(12));
  const big = Size(64, 52);
  final text = Typography.material2021(platform: defaultTargetPlatform).englishLike
      .merge(dark ? Typography.material2021(platform: defaultTargetPlatform).white : Typography.material2021(platform: defaultTargetPlatform).black);
  TextStyle label(double size) => TextStyle(fontFamily: text.labelLarge!.fontFamily, fontSize: size, fontWeight: FontWeight.w600);
  return ThemeData(
    colorScheme: scheme,
    scaffoldBackgroundColor: scheme.surface,
    appBarTheme: AppBarTheme(
      backgroundColor: scheme.surface,
      foregroundColor: scheme.onSurface,
      elevation: 0,
      scrolledUnderElevation: 1,
      centerTitle: false,
      titleTextStyle: label(21).copyWith(color: scheme.onSurface),
    ),
    filledButtonTheme: FilledButtonThemeData(
      style: FilledButton.styleFrom(minimumSize: big, shape: shape, textStyle: label(17)),
    ),
    outlinedButtonTheme: OutlinedButtonThemeData(
      style: OutlinedButton.styleFrom(
        minimumSize: big,
        shape: shape,
        side: BorderSide(color: scheme.outline),
        textStyle: label(16),
      ),
    ),
    textButtonTheme: TextButtonThemeData(
      style: TextButton.styleFrom(minimumSize: const Size(48, 48), shape: shape, textStyle: label(15)),
    ),
    inputDecorationTheme: InputDecorationTheme(
      filled: true,
      fillColor: scheme.surfaceContainerLowest,
      border: OutlineInputBorder(
        borderRadius: BorderRadius.circular(12),
        borderSide: BorderSide(color: scheme.outline),
      ),
      enabledBorder: OutlineInputBorder(
        borderRadius: BorderRadius.circular(12),
        borderSide: BorderSide(color: scheme.outline),
      ),
    ),
    dividerTheme: DividerThemeData(color: scheme.outlineVariant, space: 1, thickness: 1),
    navigationBarTheme: NavigationBarThemeData(backgroundColor: scheme.surfaceContainerLowest, height: 68),
    snackBarTheme: const SnackBarThemeData(behavior: SnackBarBehavior.floating),
    extensions: [
      Tones(
        good: dark ? const Color(0xFF7FD6A4) : const Color(0xFF14653C),
        goodBack: dark ? const Color(0xFF123524) : const Color(0xFFDDF2E5),
        care: dark ? const Color(0xFFF3C06B) : const Color(0xFF7A4B00),
        careBack: dark ? const Color(0xFF3A2B0E) : const Color(0xFFFCEBCB),
        bad: dark ? const Color(0xFFFFB4A8) : const Color(0xFF9B1C15),
        badBack: dark ? const Color(0xFF42201C) : const Color(0xFFFBE1DE),
      ),
    ],
  );
}

/// Colours that carry a meaning. They always come with a word or a sign.
class Tones extends ThemeExtension<Tones> {
  const Tones({required this.good, required this.goodBack, required this.care, required this.careBack, required this.bad, required this.badBack});
  final Color good, goodBack, care, careBack, bad, badBack;

  static Tones of(BuildContext context) => Theme.of(context).extension<Tones>()!;

  @override
  Tones copyWith() => this;

  @override
  Tones lerp(Tones? other, double t) => t < .5 ? this : other ?? this;
}

/// The company's colour, made darker or lighter until text in it can be read on every surface of the app.
Color readable(Color brand, {required bool dark}) {
  var color = HSLColor.fromColor(brand);
  if (dark && color.saturation > .5) color = color.withSaturation(.5);
  for (var i = 0; i < 40; i++) {
    final light = color.toColor().computeLuminance();
    if (dark ? light >= .36 : light <= .115) break;
    color = color.withLightness((color.lightness + (dark ? .02 : -.02)).clamp(0, 1));
  }
  return color.toColor();
}

Color? hexColor(String? hex) => hex != null && RegExp(r'^#[0-9a-fA-F]{6}$').hasMatch(hex) ? Color(0xFF000000 | int.parse(hex.substring(1), radix: 16)) : null;
