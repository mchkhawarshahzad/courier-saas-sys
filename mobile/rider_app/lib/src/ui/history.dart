import 'package:material_ui/material_ui.dart';

import '../core/api.dart';
import '../core/app_state.dart';
import 'parts.dart';
import 'stop.dart';

/// Everything this rider has done, from the server.
class HistoryPage extends StatefulWidget {
  const HistoryPage({super.key});

  @override
  State<HistoryPage> createState() => _HistoryPageState();
}

class _HistoryPageState extends State<HistoryPage> {
  final _query = TextEditingController();
  List<Map<String, dynamic>> _items = [];
  bool _more = false, _loading = true;
  String? _error;
  int _asked = 0;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  @override
  void dispose() {
    _query.dispose();
    super.dispose();
  }

  Future<void> _load({bool more = false}) async {
    final state = AppScope.read(context);
    final mine = ++_asked;
    setState(() => (_loading = true, _error = null));
    try {
      final page = await state.api!.history(before: more ? _items.last['id'] as int : null, query: _query.text.trim());
      if (!mounted || mine != _asked) return;
      setState(() => (_items = more ? [..._items, ...page.items] : page.items, _more = page.more));
    } on Offline {
      if (mounted) _error = state.t('The history needs a connection.');
    } on ApiError catch (e) {
      if (mounted) _error = e.message;
    } finally {
      if (mounted && mine == _asked) setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: Text(context.t('History'))),
    body: RefreshIndicator(
      onRefresh: _load,
      child: ListView(
        padding: const EdgeInsets.fromLTRB(14, 8, 14, 24),
        physics: const AlwaysScrollableScrollPhysics(),
        children: [
          TextField(
            controller: _query,
            textInputAction: TextInputAction.search,
            onSubmitted: (_) => _load(),
            decoration: InputDecoration(
              labelText: context.t('Number or name'),
              suffixIcon: IconButton(tooltip: context.t('Search'), onPressed: _load, icon: const Icon(Icons.search)),
            ),
          ),
          const SizedBox(height: 12),
          if (_error != null) Notice(_error!, icon: Icons.cloud_off_outlined),
          if (_items.isNotEmpty)
            Panel(
              padding: EdgeInsets.zero,
              child: Column(
                children: [
                  for (final (i, item) in _items.indexed) ...[if (i > 0) const Divider(), _tile(context, item)],
                ],
              ),
            )
          else if (!_loading && _error == null)
            Empty(icon: Icons.history, title: context.t('Nothing found'), text: context.t('Your finished stops appear here.')),
          if (_loading)
            const Padding(
              padding: EdgeInsets.all(20),
              child: Center(child: CircularProgressIndicator()),
            ),
          if (_more && !_loading) OutlinedButton(onPressed: () => _load(more: true), child: Text(context.t('Show more'))),
        ],
      ),
    ),
  );

  Widget _tile(BuildContext context, Map<String, dynamic> i) => ListTile(
    title: Text(i['name'] as String? ?? i['number'] as String? ?? ''),
    subtitle: Text('${clock(context, i['at'] as String?, day: true)}${i['number'] == null ? '' : ' · \u2066${i['number']}\u2069'}'),
    trailing: Tag(
      outcomeLabel(context, i['outcome'] as String?, i['kind'] as String),
      tone: i['outcome'] == 'failed' ? Tone.bad : (i['outcome'] == 'part' ? Tone.care : Tone.good),
    ),
    onTap: () => Navigator.push(context, MaterialPageRoute<void>(builder: (_) => _Entry(i))),
  );
}

class _Entry extends StatelessWidget {
  const _Entry(this.item);
  final Map<String, dynamic> item;

  @override
  Widget build(BuildContext context) {
    final api = AppScope.of(context).api;
    return Scaffold(
      appBar: AppBar(title: Text(kindLabel(context, item['kind'] as String))),
      body: ListView(
        padding: const EdgeInsets.all(14),
        children: [
          Panel(
            title: item['name'] as String?,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Soft((item['lines'] as List).map((l) => own('$l')).join('\n')),
                const SizedBox(height: 10),
                Facts([
                  (context.t('When'), clock(context, item['at'] as String?, day: true), false),
                  (context.t('Result'), outcomeLabel(context, item['outcome'] as String?, item['kind'] as String), false),
                  for (final (key, label, ltr) in [
                    ('number', 'Number', true),
                    ('reason', 'Reason', false),
                    ('recipient', 'Handed to', false),
                    ('collected', 'Money collected', true),
                    ('parcels', 'Parcels', false),
                    ('note', 'Note', false),
                  ])
                    if (item[key] != null) (context.t(label), '${item[key]}', ltr),
                ]),
              ],
            ),
          ),
          if (api != null)
            for (final (kind, label) in [('signature', 'Signature'), ('photo', 'Photo')])
              if (item[kind] == true)
                Panel(
                  title: context.t(label),
                  child: ColoredBox(
                    color: Colors.white,
                    child: Image.network(
                      '${api.proof(item['id'] as int, kind)}',
                      headers: api.headers,
                      height: 220,
                      fit: BoxFit.contain,
                      semanticLabel: context.t(label),
                      errorBuilder: (context, _, _) => Padding(
                        padding: const EdgeInsets.all(20),
                        child: Text(context.t('Needs a connection.'), style: const TextStyle(color: Colors.black)),
                      ),
                    ),
                  ),
                ),
        ],
      ),
    );
  }
}
