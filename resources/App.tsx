import { useLayoutEffect } from 'react';
import { ClerkProvider, useAuth, useClerk } from '@clerk/react';
import { navigate, useRoute } from './lib/router';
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
  AuthUnavailable,
  SignInPage,
  SignUpPage,
} from './pages/Auth';

const publishableKey = (import.meta.env.VITE_CLERK_PUBLISHABLE_KEY as string | undefined)?.trim();

function clerkRouterPush(to: string): void {
  navigate(to);
  window.scrollTo({ top: 0, behavior: 'instant' as ScrollBehavior });
}

function clerkRouterReplace(to: string): void {
  navigate(to, { replace: true });
  window.scrollTo({ top: 0, behavior: 'instant' as ScrollBehavior });
}

function AuthRouter({ path }: { path: string }) {
  const { isLoaded, isSignedIn, getToken } = useAuth();
  const clerk = useClerk();

  // Register before Workspace's passive effects fetch history. This avoids a
  // second loading render while still fail-closing API requests when signed out.
  useLayoutEffect(() => {
    if (!isLoaded || !isSignedIn) return;
    return registerApiTokenProvider((template) =>
      getToken(template ? { template } : undefined),
    );
  }, [isLoaded, isSignedIn, getToken]);

  const accountPath = path === '/account' || path.startsWith('/account/');
  const workspacePath = path === '/app' || path.startsWith('/app/');
  const signInPath = path === '/sign-in' || path.startsWith('/sign-in/');
  const signUpPath = path === '/sign-up' || path.startsWith('/sign-up/');
  const requiresAccount = workspacePath || accountPath;
  const isPublicPath = !requiresAccount && !signInPath && !signUpPath;

  // A Clerk outage must not look like an endless loading spinner. Never render
  // protected content from a stale signed-in state when the provider failed.
  if (clerk.status === 'error' && !isPublicPath) return <AuthUnavailable />;

  // Clerk loading must not take the public product page down with it. Protected
  // and Clerk-owned surfaces still wait for a trustworthy auth state.
  if (!isLoaded) {
    if (isPublicPath) return <Landing />;
    return <AuthLoading />;
  }

  if (requiresAccount && !isSignedIn) return <AuthRequired />;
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

  // Old bookmarks are URL normalization, not an auth operation. Do this even
  // when Clerk is missing or unable to load so the URL cannot remain stuck.
  if (normalizeAccountPath(path) !== path) return <AuthRedirect to="/account" />;

  if (!publishableKey) {
    // Keep the public product page useful during local setup, but never pretend
    // that a protected workspace is authenticated without a Clerk key.
    return path === '/' ? <Landing /> : <AuthConfiguration />;
  }

  return (
    <ClerkProvider
      publishableKey={publishableKey}
      afterSignOutUrl="/"
      routerPush={clerkRouterPush}
      routerReplace={clerkRouterReplace}
    >
      <AuthRouter path={path} />
    </ClerkProvider>
  );
}
