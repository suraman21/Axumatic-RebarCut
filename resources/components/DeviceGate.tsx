import { useCallback, useEffect, useState, type FormEvent, type ReactNode } from 'react';

type DeviceStatus = {
  pairing_enabled: boolean;
  authentication_required: boolean;
  authenticated: boolean;
  credential_present: boolean;
};

function newDeviceId(): string {
  const existing = window.localStorage.getItem('axumatic.deviceId');
  if (existing && /^[a-f0-9]{32}$/.test(existing)) return existing;
  const bytes = crypto.getRandomValues(new Uint8Array(16));
  const id = Array.from(bytes, (value) => value.toString(16).padStart(2, '0')).join('');
  window.localStorage.setItem('axumatic.deviceId', id);
  return id;
}

async function readStatus(): Promise<DeviceStatus> {
  const response = await fetch('/api/device', {
    headers: { accept: 'application/json' },
    credentials: 'same-origin',
  });
  const payload = await response.json() as {
    data?: DeviceStatus;
    error?: { message?: string; details?: { detail?: string } };
  };
  if (!response.ok || !payload.data) {
    throw new Error(payload.error?.details?.detail || payload.error?.message || `HTTP ${response.status}`);
  }
  return payload.data;
}

/**
 * Production browsers use the same one-time device pairing flow as Android,
 * but receive an HttpOnly cookie rather than a JavaScript-readable token.
 * Local/test compatibility mode leaves the existing workspace untouched.
 */
export function DeviceGate({ children }: { children: ReactNode }) {
  const [status, setStatus] = useState<DeviceStatus | null>(null);
  const [error, setError] = useState('');
  const [deviceId] = useState(newDeviceId);

  const load = useCallback(async (): Promise<void> => {
    setError('');
    try {
      setStatus(await readStatus());
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'Device status could not be read.');
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  if (error) {
    return (
      <main className="device-gate">
        <section className="device-card" role="alert">
          <h1>Device status unavailable</h1>
          <p>{error}</p>
          <button type="button" className="btn btn--primary" onClick={() => void load()}>Try again</button>
        </section>
      </main>
    );
  }

  if (status === null) {
    return <main className="device-gate"><section className="device-card"><p>Checking device access…</p></section></main>;
  }

  const needsPairing = !status.authenticated && (status.authentication_required || status.credential_present);
  if (!needsPairing) return children;
  if (!status.pairing_enabled) {
    return (
      <main className="device-gate">
        <section className="device-card">
          <h1>Device connection is disabled</h1>
          <p>Ask the server operator to enable pairing or revoke access before using this workspace.</p>
        </section>
      </main>
    );
  }
  return <BrowserPairing deviceId={deviceId} onPaired={() => window.location.reload()} />;
}

function BrowserPairing({ deviceId, onPaired }: { deviceId: string; onPaired: () => void }) {
  const [code, setCode] = useState('');
  const [name, setName] = useState('Web browser');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  async function pair(event: FormEvent): Promise<void> {
    event.preventDefault();
    setBusy(true);
    setError('');
    try {
      const response = await fetch('/api/device/pair', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { accept: 'application/json', 'content-type': 'application/json' },
        body: JSON.stringify({
          device_id: deviceId,
          device_name: name.trim() || 'Web browser',
          pairing_code: code.trim(),
          browser: true,
        }),
      });
      const payload = await response.json() as {
        error?: { message?: string; details?: { detail?: string } };
      };
      if (!response.ok || payload.error) {
        throw new Error(payload.error?.details?.detail || payload.error?.message || `HTTP ${response.status}`);
      }
      onPaired();
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'The device could not be paired.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <main className="device-gate">
      <section className="device-card">
        <p className="device-eyebrow">Axumatic RebarCut</p>
        <h1>Connect this browser</h1>
        <p>
          Connect to the existing PHP workspace without creating an account, email address, or password.
          The server will set an HttpOnly device cookie; the raw token is not stored in browser storage.
        </p>
        <label>
          Device name
          <input value={name} onChange={(event) => setName(event.target.value)} maxLength={80} />
        </label>
        <div className="device-id">
          <strong>Device ID</strong>
          <code>{deviceId}</code>
        </div>
        <p className="device-help">
          On the PHP host, run <code>php scripts/device-access.php pair --device-id {deviceId} --name “{name}”</code>.
          Enter the single-use code it prints.
        </p>
        <form onSubmit={(event) => void pair(event)}>
          <label>
            Single-use pairing code
            <input
              value={code}
              onChange={(event) => setCode(event.target.value)}
              autoComplete="off"
              required
              autoFocus
            />
          </label>
          {error ? <p className="device-error" role="alert">{error}</p> : null}
          <button type="submit" className="btn btn--primary" disabled={busy || !code.trim()}>
            {busy ? 'Connecting…' : 'Connect browser'}
          </button>
        </form>
      </section>
    </main>
  );
}
