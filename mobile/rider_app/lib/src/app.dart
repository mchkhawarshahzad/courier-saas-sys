import 'package:material_ui/material_ui.dart';

import 'core/app_state.dart';
import 'ui/home.dart';
import 'ui/sign_in.dart';
import 'ui/theme.dart';

class RiderApp extends StatelessWidget {
  const RiderApp(this.state, {super.key});
  final AppState state;

  @override
  Widget build(BuildContext context) => AppScope(
    state: state,
    child: Builder(
      builder: (context) {
        final state = AppScope.of(context);
        final brand = hexColor(state.company?.color) ?? const Color(0xFF0F4C5C);
        return MaterialApp(
          title: 'Courier Rider',
          debugShowCheckedModeBanner: false,
          locale: Locale(state.locale),
          supportedLocales: [for (final l in AppState.languages) Locale(l)],
          localizationsDelegates: GlobalMaterialLocalizations.delegates,
          theme: appTheme(Brightness.light, brand: brand),
          darkTheme: appTheme(Brightness.dark, brand: brand),
          builder: (context, child) {
            // With large letters a label inside its field would be cut off.
            final theme = Theme.of(context);
            if (MediaQuery.textScalerOf(context).scale(10) <= 14) return child!;
            return Theme(
              data: theme.copyWith(inputDecorationTheme: theme.inputDecorationTheme.copyWith(floatingLabelBehavior: FloatingLabelBehavior.always)),
              child: child!,
            );
          },
          // A new key after signing in or out, so that no page of the rider before stays open.
          home: !state.ready ? const Scaffold() : (state.signedIn ? HomeScreen(key: ValueKey(state.account)) : const SignInScreen()),
          navigatorKey: _navigator(state.account),
        );
      },
    ),
  );

  static final Map<String?, GlobalKey<NavigatorState>> _keys = {};
  static GlobalKey<NavigatorState> _navigator(String? account) => _keys.putIfAbsent(account, GlobalKey<NavigatorState>.new);
}
