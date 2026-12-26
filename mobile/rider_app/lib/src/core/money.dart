/// Exact money. The server counts with four decimals, and so does this; doubles would lose cents.
class Money implements Comparable<Money> {
  const Money._(this._units, this.currency, this.digits);

  factory Money.of(String amount, String currency, [int digits = 2]) {
    final clean = plainDigits(amount).replaceAll(',', '').trim();
    final match = RegExp(r'^(-?)(\d+)(?:\.(\d{0,4})0*)?$').firstMatch(clean);
    if (match == null) throw FormatException('Not an amount', amount);
    final units = BigInt.parse(match[2]! + (match[3] ?? '').padRight(4, '0'));
    return Money._(match[1] == '-' ? -units : units, currency, digits);
  }

  factory Money.json(Map<String, dynamic> json, [String key = 'amount']) => Money.of(json[key] as String, json['currency'] as String, json['digits'] as int);

  static Money? tryOf(String amount, String currency, int digits) {
    try {
      return Money.of(amount, currency, digits);
    } on FormatException {
      return null;
    }
  }

  final BigInt _units;
  final String currency;
  final int digits;

  bool get isZero => _units == BigInt.zero;
  bool get isNegative => _units.isNegative;

  Money operator +(Money other) {
    assert(other.currency == currency);
    return Money._(_units + other._units, currency, digits);
  }

  @override
  int compareTo(Money other) => _units.compareTo(other._units);

  /// What the server gets.
  String get amount {
    final text = _units.abs().toString().padLeft(5, '0');
    return '${isNegative ? '-' : ''}${text.substring(0, text.length - 4)}.${text.substring(text.length - 4)}';
  }

  /// What people read, written the same way as on the web pages.
  String format() {
    final step = BigInt.from(10).pow(4 - digits);
    final rounded = (_units.abs() + step ~/ BigInt.two) ~/ step;
    final text = rounded.toString().padLeft(digits + 1, '0');
    final whole = text.substring(0, text.length - digits).replaceAllMapped(RegExp(r'\B(?=(\d{3})+(?!\d))'), (_) => ',');
    return '$currency ${isNegative ? '-' : ''}$whole${digits > 0 ? '.${text.substring(text.length - digits)}' : ''}';
  }

  @override
  String toString() => format();

  @override
  bool operator ==(Object other) => other is Money && other._units == _units && other.currency == currency;

  @override
  int get hashCode => Object.hash(_units, currency);
}

/// Arabic and Urdu keyboards type their own digits and decimal sign.
String plainDigits(String text) => text.replaceAllMapped(RegExp('[٠-٩۰-۹٫٬]'), (m) {
  final c = m[0]!.codeUnitAt(0);
  return switch (c) {
    0x066B => '.',
    0x066C => ',',
    >= 0x06F0 => '${c - 0x06F0}',
    _ => '${c - 0x0660}',
  };
});
