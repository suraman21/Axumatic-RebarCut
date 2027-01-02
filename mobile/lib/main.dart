import 'package:flutter/material.dart';

import 'src/app.dart';
import 'src/app_controller.dart';

void main() {
  WidgetsFlutterBinding.ensureInitialized();
  try {
    final controller = AppController();
    runApp(AxumaticApp(controller: controller));
  } catch (error) {
    runApp(ConfigurationErrorApp(error.toString()));
  }
}
