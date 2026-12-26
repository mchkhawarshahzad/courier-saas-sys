import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:rider_app/src/l10n/texts.dart';

void main() {
  test('every text in the code is translated, with the same placeholders', () {
    final used = <String>{};
    for (final file in Directory('lib').listSync(recursive: true).whereType<File>().where((f) => f.path.endsWith('.dart') && !f.path.endsWith('texts.dart'))) {
      for (final m in RegExp(r"\bt\(\s*'((?:[^'\\]|\\.)*)'").allMatches(file.readAsStringSync())) {
        used.add(m[1]!.replaceAll(r"\'", "'"));
      }
    }
    expect(used.length, greaterThan(200));
    expect(used.difference(texts.keys.toSet()), isEmpty);
    final names = RegExp(r'\{[a-z]+\}');
    Set<String?> placeholders(String s) => {for (final m in names.allMatches(s)) m[0]};
    texts.forEach((en, both) {
      expect(placeholders(both.$1), placeholders(en), reason: en);
      expect(placeholders(both.$2), placeholders(en), reason: en);
    });
  });
}
