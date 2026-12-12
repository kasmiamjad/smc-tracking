import type { ConfigContext, ExpoConfig } from 'expo/config'

/**
 * EXPO_PUBLIC_API_URL picks the backend at build time:
 *   production (default)        https://smc-tracking.effedo.app/api/v1
 *   Android emulator → laptop   http://10.0.2.2:8000/api/v1
 */
const API_URL = process.env.EXPO_PUBLIC_API_URL ?? 'https://smc-tracking.effedo.app/api/v1'
const isLocalHttp = API_URL.startsWith('http://')

export default ({ config }: ConfigContext): ExpoConfig => ({
  ...config,
  name: 'SMC Field Ops',
  slug: 'smc-field-ops',
  version: '0.1.2',
  orientation: 'portrait',
  icon: './assets/icon.png',
  userInterfaceStyle: 'light',
  ios: {
    // Permanent once the app is created in App Store Connect.
    bundleIdentifier: 'app.effedo.smcfieldops',
    buildNumber: '1',
    supportsTablet: false,
    infoPlist: {
      // Only HTTPS to our own API; no export-compliance paperwork needed.
      ITSAppUsesNonExemptEncryption: false,
    },
  },
  android: {
    // Permanent once published to Google Play; change it before the first store upload if needed.
    package: 'app.effedo.smcfieldops',
    versionCode: 3,
    adaptiveIcon: {
      backgroundColor: '#1A5A47',
      foregroundImage: './assets/android-icon-foreground.png',
      backgroundImage: './assets/android-icon-background.png',
      monochromeImage: './assets/android-icon-monochrome.png',
    },
    // No tracking without location; nothing else is requested.
    permissions: [
      'ACCESS_FINE_LOCATION',
      'ACCESS_COARSE_LOCATION',
      'ACCESS_BACKGROUND_LOCATION',
      'FOREGROUND_SERVICE',
      'FOREGROUND_SERVICE_LOCATION',
      'POST_NOTIFICATIONS',
    ],
    blockedPermissions: ['android.permission.RECORD_AUDIO', 'android.permission.READ_CONTACTS'],
    predictiveBackGestureEnabled: false,
  },
  plugins: [
    [
      'expo-location',
      {
        isAndroidBackgroundLocationEnabled: true,
        isAndroidForegroundServiceEnabled: true,
        // iOS: "location" background mode, plus the texts shown in the permission prompts (Apple reviews these).
        isIosBackgroundLocationEnabled: true,
        locationWhenInUsePermission: 'SMC Field Ops shares your location with dispatch only while you are checked in to a shift.',
        locationAlwaysAndWhenInUsePermission:
          'Choose "Always" so your location keeps updating while you are checked in, even with the phone locked or the app closed. Nothing is shared outside your shifts.',
        locationAlwaysPermission: 'SMC Field Ops shares your location with dispatch only while you are checked in to a shift.',
      },
    ],
    [
      // White Saudi Motorsport logo on brand green (assets/splash-icon.png).
      'expo-splash-screen',
      { image: './assets/splash-icon.png', imageWidth: 240, resizeMode: 'contain', backgroundColor: '#1A5A47' },
    ],
    'expo-secure-store',
    'expo-sqlite',
    [
      'expo-build-properties',
      {
        android: {
          // Plain HTTP is only allowed for a local development backend.
          usesCleartextTraffic: isLocalHttp,
          // The SDK's default CMake 3.22 bundles ninja 1.10, which fails on Windows paths
          // over 260 characters (React Native codegen nests deeply). 3.31 ships ninja 1.12.
          cmakeVersion: '3.31.6',
        },
      },
    ],
  ],
  extra: { apiUrl: API_URL },
})
