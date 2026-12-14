# Program Chair Google SSO: Expo Frontend

Follow these steps in order to add Google sign-in to the ScanFusion Expo app
and connect it to the Laravel API.

> **Use an Expo development build, not Expo Go.** The Google Sign-In package
> needs native code and does not run in Expo Go. EAS can build the app in the
> cloud, so Android Studio is not required.

## What the app will do

1. Sign in with Google and get a Google **ID token**.
2. Send the ID token to Laravel.
3. Receive and securely store a Laravel **Sanctum token**.
4. Send that Sanctum token with later API requests.

## Before starting

- Confirm the Laravel team has set up `POST /api/program-chair/auth/google`.
  See the [backend guide](./PROGRAM_CHAIR_GOOGLE_SSO_BACKEND_GUIDE.md).
- Make sure a superadmin has created an active Program Chair account with a
  department and the same email as the Google account used for testing.
- Do all Expo and EAS commands in the **Expo app folder**—the folder with the
  frontend `package.json` and Expo config. Do not run them in
  `scanfusion-api`.

## 1. Set the Android package name and EAS project

In the Expo app's `app.json` (or `app.config.js`), make sure this is set.
Merge it into the existing config; do not replace the whole file.

```json
"android": {
  "package": "com.yourteam.scanfusion"
}
```

Ask the frontend team to choose the final package name. It must be unique and
should stay the same after release.

In the Expo app folder, log in to EAS and configure the mobile app:

```powershell
npx eas-cli@latest login
npx eas-cli@latest build:configure
```

Check that EAS links this Expo app to the **mobile app's** EAS project. Do not
reuse a project accidentally created from the Laravel folder.

## 2. Create the Google OAuth clients

Use the same Google Cloud project as the Laravel backend.

1. Create or find a **Web application** OAuth client. The app uses this ID to
   request an ID token, and Laravel uses the same ID to verify it.
2. Get the SHA-1 for the EAS Android signing key:

   ```powershell
   npx eas-cli@latest credentials -p android
   ```

   Select the **development** profile and download its keystore credentials.
   Keep the keystore and `credentials.json` private—never commit or share
   them. Use the `keyAlias`, keystore path, and password in those credentials:

   ```powershell
   keytool -list -v -keystore "C:\path\to\keystore.jks" -alias YOUR_KEY_ALIAS
   ```

   Enter the keystore password when prompted, then copy the `SHA1` value.
   `keytool` is included with a Java JDK; Android Studio is not required.
3. Create an **Android** OAuth client using the exact Android package name and
   the SHA-1 you copied.
4. If the Google consent screen is in testing mode, add the Program Chair's
   Google account as a test user.

For this native flow, leave browser redirect URI setup aside. Do not enter the
Laravel server IP or Expo Go URL as a Google redirect URI. If the app later
supports iOS, create an iOS OAuth client and configure its URL scheme too.

## 3. Install Google Sign-In and secure storage

In the Expo app folder, run:

```powershell
npx expo install expo-dev-client expo-secure-store
npm install react-native-nitro-google-signin react-native-nitro-modules
```

Use the package manager the frontend project already uses if it is not npm.

## 4. Add the Expo plugin

Add `"react-native-nitro-google-signin"` to the existing `expo.plugins` list
in `app.json` or `app.config.js`. Keep all existing settings and plugins.

```json
"plugins": [
  "react-native-nitro-google-signin"
]
```

With the explicit Web client ID in the next step, this Android setup does not
need Firebase or `google-services.json`.

## 5. Add the Web client ID

In the Expo app's local environment file, add the **Web client ID**:

```dotenv
EXPO_PUBLIC_GOOGLE_WEB_CLIENT_ID=your-web-client-id.apps.googleusercontent.com
```

For EAS cloud builds, make this same variable available in the EAS development
environment. A `EXPO_PUBLIC_` value is included in the app, so it is not a
secret. Never put a Google client secret in the app.

## 6. Add the sign-in code

Create a file such as `src/auth/signInProgramChair.ts`. Change the `api` import
to the path of the frontend's existing Axios instance, whose `baseURL` should
end in `/api`.

```ts
import * as SecureStore from 'expo-secure-store';
import {
  GoogleOneTapSignIn,
  isNoSavedCredentialFoundResponse,
  isSuccessResponse,
} from 'react-native-nitro-google-signin';
import { api } from '../api';

const webClientId = process.env.EXPO_PUBLIC_GOOGLE_WEB_CLIENT_ID;

if (!webClientId) {
  throw new Error('EXPO_PUBLIC_GOOGLE_WEB_CLIENT_ID is missing.');
}

GoogleOneTapSignIn.configure({ webClientId });

export async function signInProgramChair() {
  await GoogleOneTapSignIn.checkPlayServices();

  let result = await GoogleOneTapSignIn.signIn();
  if (isNoSavedCredentialFoundResponse(result)) {
    result = await GoogleOneTapSignIn.createAccount();
  }
  if (isNoSavedCredentialFoundResponse(result)) {
    result = await GoogleOneTapSignIn.presentExplicitSignIn();
  }
  if (!isSuccessResponse(result)) {
    return null; // User cancelled sign-in.
  }

  const idToken = result.data.idToken;
  if (!idToken) {
    throw new Error('Google did not return an ID token.');
  }

  const { data } = await api.post(
    '/program-chair/auth/google',
    { id_token: idToken },
  );

  await SecureStore.setItemAsync('api_token', data.token);
  return data.user;
}
```

Call `signInProgramChair()` from the sign-in screen. If it returns `null`, the
user cancelled. Show an error if it throws; do not treat a failed API request
as a successful sign-in.

The request sent to Laravel is:

```http
POST /api/program-chair/auth/google
Content-Type: application/json

{"id_token":"GOOGLE_ID_TOKEN"}
```

Laravel returns `{ "token_type": "Bearer", "token": "...", "user": {...} }`.
Store the returned Sanctum token—not the Google ID token.

## 7. Attach the Sanctum token to API requests

Add this to the existing Axios setup (or equivalent request helper):

```ts
api.interceptors.request.use(async (config) => {
  const token = await SecureStore.getItemAsync('api_token');
  if (token) {
    config.headers.Authorization = `Bearer ${token}`;
  }
  return config;
});
```

Use the returned user in the app's auth state and show the Program Chair
dashboard. On logout, call `POST /api/logout`, delete `api_token` from
SecureStore, and clear the app's user state.

## 8. Build and test on a phone

From the Expo app folder, build the Android development client:

```powershell
npx eas-cli@latest build --profile development --platform android
```

Install the build on the phone. Start the frontend development server:

```powershell
npx expo start --dev-client
```

Start Laravel on the backend computer, allowing the phone to reach it:

```powershell
php artisan serve --host=0.0.0.0 --port=8000
```

Set the frontend API base URL to the computer's LAN IP, for example:

```text
http://192.168.68.130:8000/api
```

Replace the IP if it changes. On a phone, `localhost` means the phone itself.
Keep the phone and computer on the same network and allow Laravel through the
computer's firewall.

Sign in using the Google account assigned to the active Program Chair. Confirm
that a protected request such as `GET /api/me` succeeds with the Sanctum token.

## If something fails

- **Expo Go / Nitro module error:** install and open the EAS development
  build, not Expo Go.
- **Google `DEVELOPER_ERROR`:** check the package name, EAS signing SHA-1, and
  that `webClientId` is the Web client ID.
- **API 404:** confirm Laravel has the Google sign-in route and the URL
  includes `/api/program-chair/auth/google`.
- **API 401:** check the ID token and that Laravel uses the same Web client ID.
- **API 403:** check that the Google email belongs to an active, provisioned
  Program Chair with a department.
- **Phone cannot reach Laravel:** use the computer's LAN IP, not `localhost`.

## References

- [Backend setup guide](./PROGRAM_CHAIR_GOOGLE_SSO_BACKEND_GUIDE.md)
- [Expo development builds](https://docs.expo.dev/develop/development-builds/introduction/)
- [Nitro Google Sign-In Expo setup](https://react-native-nitro-google-sign-in.github.io/docs/setup/expo)
- [Nitro Google Sign-In Google Cloud setup](https://react-native-nitro-google-sign-in.github.io/docs/setup/google-cloud)
