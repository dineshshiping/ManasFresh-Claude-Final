import 'package:material_ui/material_ui.dart';

import 'src/app.dart';
import 'src/config/app_config.dart';

void main() {
  WidgetsFlutterBinding.ensureInitialized();
  final configError = AppConfig.validationError();
  runApp(
    configError == null
        ? const ManasFreshApp()
        : ConfigErrorApp(message: configError),
  );
}
