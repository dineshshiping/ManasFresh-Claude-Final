import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';

import '../providers/data_providers.dart';
import '../widgets/common.dart';

class SplashScreen extends StatelessWidget {
  const SplashScreen({super.key});

  @override
  Widget build(BuildContext context) => Scaffold(
    body: Center(
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          Image.asset(
            'assets/images/logo.png',
            width: 96,
            height: 96,
            semanticLabel: 'ManasFresh',
          ),
          const SizedBox(height: 16),
          const CircularProgressIndicator(),
        ],
      ),
    ),
  );
}

class MaintenanceScreen extends StatelessWidget {
  const MaintenanceScreen({super.key});

  @override
  Widget build(BuildContext context) => Scaffold(
    body: SafeArea(
      child: Center(
        child: Padding(
          padding: const EdgeInsets.all(32),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Icon(
                Icons.construction,
                size: 64,
                color: Theme.of(context).colorScheme.primary,
              ),
              const SizedBox(height: 16),
              Text(
                "We'll be back soon",
                style: Theme.of(context).textTheme.headlineSmall,
              ),
              const SizedBox(height: 8),
              const Text(
                'The store is under maintenance. Orders and account changes are paused.',
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 24),
              OutlinedButton.icon(
                icon: const Icon(Icons.refresh),
                label: const Text('Check again'),
                onPressed: () async {
                  final s = context.read<SettingsProvider>();
                  await s.load();
                  if (s.settings != null) {
                    s.setMaintenance(s.settings!.maintenance);
                  }
                },
              ),
            ],
          ),
        ),
      ),
    ),
  );
}

class ErrorScreenBody extends StatelessWidget {
  const ErrorScreenBody({
    super.key,
    required this.message,
    required this.onRetry,
  });

  final String message;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) => SafeArea(
    child: ErrorView(message: message, onRetry: onRetry),
  );
}
