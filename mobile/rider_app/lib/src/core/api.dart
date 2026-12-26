import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:http/http.dart' as http;

/// The server did not answer: no connection, or a bad one. What was sent may still have arrived.
class Offline implements Exception {
  const Offline([this.cause]);
  final Object? cause;
}

/// The server answered with a refusal. [code] is for the app, [message] for the rider.
class ApiError implements Exception {
  const ApiError(this.status, this.message, {this.code});
  final int status;
  final String? code;
  final String message;

  bool get signedOut => status == 401;
  bool get temporary => status >= 500 || status == 429 || status == 408;

  @override
  String toString() => message;
}

class Company {
  const Company({required this.name, required this.forgotPassword, this.color, this.logo});
  final String name;
  final String forgotPassword;
  final String? color;
  final String? logo;
}

/// The API of one company, on the company's own address.
class Api {
  Api(this.client, this.base, {required this.version, this.token, this.locale = 'en'});

  final http.Client client;
  final Uri base;
  final String version;
  String? token;
  String locale;

  static const Duration patience = Duration(seconds: 25);

  /// The address a rider typed or scanned, as the start of every request. Plain HTTP only for a test server.
  static Uri? address(String text, {bool insecure = false}) {
    var value = text.trim().toLowerCase();
    if (value.isEmpty) return null;
    if (!value.contains('://')) value = '${insecure && _isLocal(value.split(RegExp('[:/]')).first) ? 'http' : 'https'}://$value';
    final uri = Uri.tryParse(value);
    if (uri == null || uri.host.isEmpty || (!uri.host.contains('.') && !_isLocal(uri.host)) || uri.host.contains(RegExp(r'[^a-z0-9.-]'))) return null;
    if (uri.scheme != 'https' && !(insecure && uri.scheme == 'http' && _isLocal(uri.host))) return null;
    return Uri(scheme: uri.scheme, host: uri.host, port: uri.hasPort ? uri.port : null);
  }

  static bool _isLocal(String host) => host == 'localhost' || host.endsWith('.localhost') || host == '10.0.2.2' || host == '127.0.0.1';

  Future<Company> company() async {
    final json = await _json('GET', '/company');
    if (json is! Map || json['name'] is! String) throw const ApiError(404, '', code: 'not_found');
    return Company(name: json['name'] as String, color: json['color'] as String?, logo: json['logo'] as String?, forgotPassword: json['forgot_password'] as String);
  }

  /// Signs in and returns the token and the public id of the rider.
  Future<({String token, String rider, String name})> signIn({
    required String email,
    required String password,
    required String installation,
    required String phone,
    required String platform,
  }) async {
    final json = await _json('POST', '/session', {'email': email, 'password': password, 'installation': installation, 'name': phone, 'platform': platform, 'version': version});
    return (token: json['token'] as String, rider: json['rider']['id'] as String, name: json['rider']['name'] as String);
  }

  Future<void> updateSession({String? pushToken}) => _json('PUT', '/session', {'push_token': pushToken});

  Future<void> signOut() => _json('DELETE', '/session');

  /// The work of the day, or null when it is still the same as [etag].
  Future<({Map<String, dynamic> json, String? etag})?> work(String? etag) async {
    final response = await _send(http.Request('GET', _url('/work')), headers: {'If-None-Match': ?etag});
    if (response.statusCode == 304) return null;
    return (json: _read(response) as Map<String, dynamic>, etag: response.headers['etag']);
  }

  Future<List<ActionResult>> actions(List<Map<String, dynamic>> actions, {required bool attended}) async {
    final json = await _json('POST', '/actions', {'clock': DateTime.now().toUtc().toIso8601String(), 'attended': attended, 'actions': actions});
    return [for (final r in json['results'] as List) ActionResult(r['uuid'] as String, r['status'] as String, r['message'] as String?)];
  }

  Future<void> upload(String uuid, String kind, File file) async {
    final request = http.MultipartRequest('POST', _url('/uploads'))
      ..fields.addAll({'uuid': uuid, 'kind': kind})
      ..files.add(await http.MultipartFile.fromPath('file', file.path, filename: kind == 'signature' ? 'signature.png' : 'photo.jpg'));
    _read(await _send(request, patience: const Duration(seconds: 90)));
  }

  Future<void> positions(List<Map<String, dynamic>> points) => _json('POST', '/positions', {'clock': DateTime.now().toUtc().toIso8601String(), 'points': points});

  Future<String> sendCode(String stop) async => (await _json('POST', '/stops/$stop/code'))['message'] as String;

  Future<String> handIn(String operation, String currency, List<String> collections) async =>
      (await _json('POST', '/cash', {'operation_id': operation, 'currency': currency, 'collections': collections}))['message'] as String;

  Future<({List<Map<String, dynamic>> items, bool more})> history({int? before, String query = ''}) async {
    final json = await _json('GET', Uri(path: '/history', queryParameters: {'before': ?before?.toString(), if (query.isNotEmpty) 'q': query}).toString());
    return (items: (json['items'] as List).cast<Map<String, dynamic>>(), more: json['more'] as bool);
  }

  Uri proof(int attempt, String kind) => _url('/history/$attempt/$kind');

  Map<String, String> get headers => {'Accept': 'application/json', 'X-App-Version': version, 'X-Locale': locale, if (token != null) 'Authorization': 'Bearer $token'};

  Uri _url(String path) => Uri.parse('$base/api/rider/v1$path');

  Future<dynamic> _json(String method, String path, [Object? body]) async {
    final request = http.Request(method, _url(path));
    if (body != null) {
      request.headers['Content-Type'] = 'application/json';
      request.body = jsonEncode(body);
    }
    return _read(await _send(request));
  }

  Future<http.Response> _send(http.BaseRequest request, {Map<String, String> headers = const {}, Duration patience = patience}) async {
    request.headers.addAll({...this.headers, ...headers});
    request.followRedirects = false;
    try {
      return await http.Response.fromStream(await client.send(request).timeout(patience)).timeout(patience);
    } on TimeoutException catch (e) {
      throw Offline(e);
    } on SocketException catch (e) {
      throw Offline(e);
    } on HttpException catch (e) {
      throw Offline(e);
    } on TlsException catch (e) {
      throw Offline(e);
    } on http.ClientException catch (e) {
      throw Offline(e);
    }
  }

  dynamic _read(http.Response response) {
    final isJson = (response.headers['content-type'] ?? '').contains('json');
    if (response.statusCode >= 200 && response.statusCode < 300) {
      if (response.body.isEmpty) return null;
      // A sign-in page of a public Wi-Fi answers every address with 200 and HTML.
      if (!isJson) throw const Offline('not json');
      return jsonDecode(utf8.decode(response.bodyBytes));
    }
    if (!isJson) {
      if (response.statusCode >= 300 && response.statusCode < 400) throw const Offline('redirect');
      throw ApiError(response.statusCode, '');
    }
    final json = jsonDecode(utf8.decode(response.bodyBytes)) as Map<String, dynamic>;
    final errors = json['errors'];
    final first = errors is Map && errors.isNotEmpty ? (errors.values.first as List).first as String : null;
    throw ApiError(response.statusCode, first ?? (json['message'] as String? ?? ''), code: json['code'] as String?);
  }
}

class ActionResult {
  const ActionResult(this.uuid, this.status, this.message);
  final String uuid;

  /// done, refused, missing (a file has not arrived) or error (the server had a problem).
  final String status;
  final String? message;
}
