import { useEffect } from 'react';
import { SignIn, SignOutButton, SignUp, UserProfile } from '@clerk/react';

export function AuthLoading() {
  return (
    <main className="page section">
      <div className="panel">
        <div className="panel__body">
          <p role="status">Loading your account…</p>
        </div>
      </div>
    </main>
  );
}

export function AuthConfiguration() {
  return (
    <main className="page section auth-page">
      <div className="panel auth-card">
        <div className="panel__head">
          <h1>Connect sign-in</h1>
        </div>
        <div className="panel__body stack">
          <p>
            Set <code>VITE_CLERK_PUBLISHABLE_KEY</code> to the public key for your shared Clerk
            application, then rebuild the web bundle.
          </p>
          <p className="muted">
            The PHP API also needs <code>CLERK_ISSUER</code> (or <code>CLERK_DOMAIN</code>) and
            MariaDB migrations before protected workspace requests can succeed.
          </p>
        </div>
      </div>
    </main>
  );
}

export function AuthRequired() {
  return (
    <main className="page section auth-page">
      <div className="panel auth-card">
        <div className="panel__head">
          <h1>Sign in to your workspace</h1>
        </div>
        <div className="panel__body stack">
          <p className="muted">Your schedules and cutting plans are private to your RebarCut account.</p>
          <div className="row">
            <a className="btn btn--primary" href="/sign-in">Sign in</a>
            <a className="btn btn--ghost" href="/sign-up">Create an account</a>
          </div>
        </div>
      </div>
    </main>
  );
}

export function SignInPage() {
  return (
    <main className="page section auth-page">
      <div className="auth-card">
        <SignIn
          routing="path"
          path="/sign-in"
          signUpUrl="/sign-up"
          forceRedirectUrl="/app"
        />
      </div>
    </main>
  );
}

export function SignUpPage() {
  return (
    <main className="page section auth-page">
      <div className="auth-card">
        <SignUp
          routing="path"
          path="/sign-up"
          signInUrl="/sign-in"
          forceRedirectUrl="/app"
        />
      </div>
    </main>
  );
}

export function AccountPage() {
  return (
    <main className="page section auth-page">
      <div className="panel auth-card">
        <div className="panel__head">
          <div>
            <h1>Your account</h1>
            <p className="muted">Manage your profile, security, and sign-out from Clerk.</p>
          </div>
        </div>
        <div className="panel__body stack">
          <UserProfile routing="path" path="/account" />
          <div className="row">
            <SignOutButton>
              <button type="button" className="btn btn--ghost">Sign out</button>
            </SignOutButton>
            <a className="btn btn--quiet" href="/app">Back to workspace</a>
          </div>
        </div>
      </div>
    </main>
  );
}

export function AuthRedirect({ to }: { to: string }) {
  useEffect(() => {
    window.history.replaceState({}, '', to);
    window.dispatchEvent(new PopStateEvent('popstate'));
  }, [to]);
  return <AuthLoading />;
}
