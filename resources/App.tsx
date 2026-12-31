import { useEffect, useState } from 'react';
import { ClerkProvider, useAuth } from '@clerk/react';
import { useRoute } from './lib/router';
import { registerApiTokenProvider } from './lib/apiAuth';
import { normalizeAccountPath } from './lib/account';
import { Landing } from './pages/Landing';
import { Workspace } from './pages/Workspace';
import {
  AccountPage,
  AuthConfiguration,
  AuthLoading,
  AuthRedirect,
  AuthRequired,
  SignInPage,
  SignUpPage,
} from './pages/Auth';

const publishableKey = (import.meta.env.VITE_CLERK_PUBLISHABLE_KEY as string | undefined)?.trim();

function AuthRouter({ path }: { path: string }) {
  const { isLoaded, isSignedIn, getToken } = useAuth();
  const [tokenReady, setTokenReady] = useState(false);

  useEffect(() => {
    if (!isLoaded || !isSignedIn) {
      setTokenReady(false);
      return;
    }
    const unregister = registerApiTokenProvider((template) =>
      getToken(template ? { template } : undefined),
    );
    // Do not let Workspace's history effect call the API before the token
    // reader has been registered.
    setTokenReady(true);
    return unregister;
  }, [isLoaded, isSignedIn, getToken]);

  if (!isLoaded) return <AuthLoading />;

  const accountPath = path === '/account' || path.startsWith('/account/');
  const workspacePath = path === '/app' || path.startsWith('/app/');
  const signInPath = path === '/sign-in' || path.startsWith('/sign-in/');
  const signUpPath = path === '/sign-up' || path.startsWith('/sign-up/');
  const requiresAccount = workspacePath || accountPath;
  const accountPathChanged = normalizeAccountPath(path) !== path;

  if (accountPathChanged && isSignedIn) return <AuthRedirect to="/account" />;
  if (requiresAccount && !isSignedIn) return <AuthRequired />;
  if (requiresAccount && !tokenReady) return <AuthLoading />;
  if (isSignedIn && (signInPath || signUpPath)) {
    return <AuthRedirect to="/app" />;
  }

  if (signInPath) return <SignInPage />;
  if (signUpPath) return <SignUpPage />;
  if (accountPath) return <AccountPage />;
  if (workspacePath) return <Workspace path={path} />;
  return <Landing />;
}

/**
 * Public marketing and Clerk account surfaces share one bundle. PHP still
 * serves every deep link; Clerk handles identity, while the PHP API remains
 * the authority for Bearer-token verification and authorization.
 */
export function App() {
  const [path] = useRoute();

  if (!publishableKey) {
    // Keep the public product page useful during local setup, but never pretend
    // that a protected workspace is authenticated without a Clerk key.
    return path === '/' ? <Landing /> : <AuthConfiguration />;
  }

  return (
    <ClerkProvider publishableKey={publishableKey} afterSignOutUrl="/">
      <AuthRouter path={path} />
    </ClerkProvider>
  );
}
