import 'dart:convert';

/// A day as the server describes it.
Map<String, dynamic> day() => jsonDecode(
  jsonEncode({
    'company': {'name': 'Alpha Couriers', 'timezone': 'Asia/Karachi', 'today': '2026-06-15', 'currency': 'PKR', 'map_tiles': null},
    'rider': {
      'id': '01R',
      'user': 7,
      'name': 'Bilal Rider',
      'email': 'bilal@example.com',
      'code': 'R-7',
      'vehicle': 'LEA-1',
      'pickups': true,
      'deliveries': true,
      'branch': {
        'name': 'Lahore',
        'phone': '+92 42 111',
        'position': [31.52, 74.35],
      },
    },
    'duty': {'state': 'available', 'since': '2026-06-15T04:00:00+00:00', 'until': null, 'next': null},
    'rules': {
      'proofs': ['signature', 'photo'],
      'windows': ['09:00-12:00', '12:00-15:00'],
      'relations': {'self': 'The receiver', 'family': 'Family'},
      'reasons': {
        'delivery': {'unavailable': 'Nobody there', 'other_day': 'Wants another day'},
        'pickup': {'not_ready': 'Not ready'},
        'return': {'closed': 'Closed'},
      },
    },
    'runs': [
      {
        'id': 'RUN1',
        'number': 'RUN-0001',
        'date': '2026-06-15',
        'status': 'started',
        'vehicle': null,
        'started_at': '2026-06-15T05:00:00+00:00',
        'finished_at': null,
        'stops': [
          stop('S1', name: 'Rafiq Ahmed', number: 'ALP100', pieces: ['ALP100-1'], due: '1500', status: 'loaded', instructions: 'Blue gate, ring twice.'),
          stop('S2', name: 'Sana Malik', number: 'ALP200', pieces: ['ALP200-1', 'ALP200-2'], due: '900', least: '100', status: 'loaded'),
          stop('S3', name: 'Omar Traders', kind: 'pickup', number: 'ALP300', pieces: ['ALP300-1'], mine: false),
          stop('S4', name: 'Gulberg Books', kind: 'pickup', mine: false),
        ],
      },
      {
        'id': 'RUN2',
        'number': 'RUN-0002',
        'date': '2026-06-16',
        'status': 'planned',
        'vehicle': null,
        'started_at': null,
        'finished_at': null,
        'stops': [
          stop('S5', name: 'Hina', number: 'ALP500', pieces: ['ALP500-1', 'ALP500-2'], mine: false),
        ],
      },
    ],
    'cash': {
      'held': [
        {
          'currency': 'PKR',
          'digits': 2,
          'total': '250.0000',
          'items': [
            {'id': 'C1', 'number': 'ALP090', 'kind': 'delivery', 'at': '2026-06-15T05:30:00+00:00', 'amount': '250.0000'},
          ],
        },
      ],
      'pay': {'currency': 'PKR', 'digits': 2, 'amount': '1240.0000'},
      'missing': <Object>[],
      'handed_in': [
        {
          'number': 'CT-1',
          'at': '2026-06-14T14:00:00+00:00',
          'to': 'Till Lahore',
          'amount': {'currency': 'PKR', 'digits': 2, 'amount': '9000.0000'},
          'counted': true,
          'difference': null,
          'decision': null,
        },
      ],
    },
    'notices': <Object>[],
  }),
) as Map<String, dynamic>;

Map<String, dynamic> stop(
  String id, {
  required String name,
  String kind = 'delivery',
  String? number,
  List<String> pieces = const [],
  String? due,
  String? least,
  String status = 'assigned',
  bool mine = true,
  String? instructions,
}) => {
  'id': id,
  'kind': kind,
  'status': status,
  'name': name,
  'company': null,
  'phone': '+92 300 1234567',
  'lines': ['12 Mall Road', 'Lahore 54000'],
  'position': [31.5, 74.3],
  'window': '09:00-12:00',
  'priority': false,
  'instructions': instructions,
  'number': number,
  'service': 'Standard',
  'weight': '1.200',
  'cod': due != null,
  'exchange': false,
  'code_by_email': true,
  'merchant': null,
  'expected_parcels': null,
  'note': null,
  'pieces': [
    for (final p in pieces) {'code': p, 'at': mine ? 'person' : (kind == 'pickup' ? 'sender' : 'branch'), 'mine': mine},
  ],
  'due': due == null ? null : {'currency': 'PKR', 'digits': 2, 'total': '$due.0000', 'least': '${least ?? due}.0000'},
  'result': null,
};
