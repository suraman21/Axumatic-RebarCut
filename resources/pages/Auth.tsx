import { useEffect, useState } from 'react';
import { SignIn, SignOutButton, SignUp, UserProfile, useUser } from '@clerk/react';
import { accountDisplayName, accountInitials, accountProfileAppearance } from '../lib/account';
import { navigate } from '../lib/router';
import { AppLink } from '../components/AppLink';

export function AuthLoading() {
  const [timedOut, setTimedOut] = useState(false);

  useEffect(() => {
    // Clerk normally reports either ready or error. Keep a bounded fallback for
    // a stalled script/request so a network failure cannot trap the UI here.
    const timeout = window.setTimeout(() => setTimedOut(true), 8_000);
    return () => window.clearTimeout(timeout);
  }, []);

  if (timedOut) return <AuthUnavailable />;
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

export function AuthUnavailable() {
  return (
    <main className="page section auth-page">
      <div className="panel auth-card">
        <div className="panel__head">
          <h1>We couldn’t load your account</h1>
        </div>
        <div className="panel__body stack">
          <p role="alert">
            Sign-in is temporarily unavailable. We could not verify your account, and no workspace data was changed.
          </p>
          <p className="muted">
            Check your connection and try again. You can return to the public site in the meantime.
          </p>
          <div className="row">
            <button type="button" className="btn btn--primary" onClick={() => window.location.reload()}>
              Try again
            </button>
            <AppLink to="/" className="btn btn--ghost">Back to home</AppLink>
          </div>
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
            <AppLink to="/sign-in" className="btn btn--primary">Sign in</AppLink>
            <AppLink to="/sign-up" className="btn btn--ghost">Create an account</AppLink>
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

function AccountAvatar({ name, imageUrl }: { name: string; imageUrl?: string }) {
  if (imageUrl) {
    return <img className="account-summary__avatar" src={imageUrl} alt="" />;
  }
  return (
    <div className="account-summary__avatar account-summary__avatar--initials" aria-hidden="true">
      {accountInitials(name)}
    </div>
  );
}

export function AccountPage() {
  const { user } = useUser();
  const email = user?.primaryEmailAddress?.emailAddress;
  const displayName = accountDisplayName(user?.fullName, email);

  return (
    <main className="page section auth-page account-page">
      <div className="account-shell">
        <div className="page-head">
          <div>
            <span className="eyebrow">Account settings</span>
            <h1>Profile &amp; settings</h1>
            <p>Manage your personal details, sign-in methods and security.</p>
          </div>
          <AppLink to="/app" className="btn btn--ghost">Back to workspace</AppLink>
        </div>

        <div className="account-layout">
          <aside className="panel account-summary" aria-label="Account summary">
            <div className="panel__body">
              <AccountAvatar name={displayName} imageUrl={user?.imageUrl ?? undefined} />
              <div className="account-summary__identity">
                <h2>{displayName}</h2>
                <p className="muted">{email ?? 'Clerk account'}</p>
              </div>
              <span className="pill"><span className="pill__dot" />Clerk secured</span>
              <div className="account-summary__note">
                <strong>One account, everywhere</strong>
                <p className="muted">Your web and mobile sessions use this same Clerk profile.</p>
              </div>
              <SignOutButton>
                <button type="button" className="btn btn--ghost btn--block">Sign out</button>
              </SignOutButton>
            </div>
          </aside>

          <section className="panel account-profile" aria-labelledby="account-profile-title">
            <div className="panel__head">
              <div>
                <h2 id="account-profile-title">Profile &amp; security</h2>
                <p className="muted">Edit your name, photo, email addresses and connected accounts.</p>
              </div>
            </div>
            <div className="panel__body account-profile__body">
              <UserProfile
                routing="path"
                path="/account"
                apiKeysProps={{ hide: true }}
                appearance={accountProfileAppearance}
              />
            </div>
          </section>
        </div>

        <p className="muted account-footnote">
          Profile changes stay in Clerk. Your schedules and cutting plans remain private to your RebarCut account.
        </p>
      </div>
    </main>
  );
}

export function AuthRedirect({ to }: { to: string }) {
  useEffect(() => {
    navigate(to, { replace: true });
  }, [to]);
  return <AuthLoading />;
}
