import 'dart:convert';

import 'package:http/http.dart' as http;

import 'work.dart';

/// Answers like the server, and remembers what it was sent.
class Server {
  Map<String, dynamic> work = day();
  final List<Map<String, dynamic>> actions = [];
  final List<String> uploads = [];
  String? refuse;
  int signIns = 0;
  int positions = 0;

  Future<http.Response> answer(http.Request request) async {
    http.Response json(Object body, [int status = 200]) => http.Response.bytes(utf8.encode(jsonEncode(body)), status, headers: {'content-type': 'application/json'});
    final path = request.url.path.split('/v1').last;
    switch ('${request.method} $path') {
      case 'GET /company':
        return request.url.host == 'alpha.example.com'
            ? json({'name': 'Alpha Couriers', 'logo': null, 'color': '#7A1F3D', 'forgot_password': 'https://alpha.example.com/rider/forgot-password'})
            : http.Response('<h1>404</h1>', 404, headers: {'content-type': 'text/html'});
      case 'POST /session':
        signIns++;
        return jsonDecode(request.body)['password'] == 'right'
            ? json({
                'token': 'T',
                'rider': {'id': '01R', 'name': 'Bilal Rider'},
              }, 201)
            : json({
                'message': 'x',
                'errors': {
                  'email': ['These details are not right.'],
                },
              }, 422);
      case 'GET /work':
        return json(work);
      case 'POST /actions':
        final all = (jsonDecode(request.body)['actions'] as List).cast<Map<String, dynamic>>();
        actions.addAll(all);
        return json({
          'results': [
            for (final a in all) {'uuid': a['uuid'], 'status': refuse == null ? 'done' : 'refused', 'message': refuse},
          ],
        });
      case 'GET /history':
        return json({
          'more': false,
          'items': [
            {
              'id': 9,
              'at': '2026-06-14T10:00:00+00:00',
              'kind': 'delivery',
              'outcome': 'delivered',
              'number': 'ALP090',
              'name': 'Sana Malik',
              'lines': ['12 Mall Road'],
              'reason': null,
              'note': null,
              'parcels': null,
              'recipient': 'Sana',
              'collected': 'PKR 250.00',
              'signature': false,
              'photo': false,
            },
          ],
        });
      case 'POST /cash':
        return json({'message': 'Handed in: PKR 250.00. The branch counts it now.', 'number': 'CT-2'});
    }
    if (path == '/uploads') uploads.add(path);
    if (path == '/positions') positions++;
    return http.Response('', 204);
  }
}
