import assert from 'node:assert/strict';
import { after, test } from 'node:test';
import path from 'node:path';
import React, { useEffect } from 'react';
import TestRenderer, { act } from 'react-test-renderer';
import { createServer } from 'vite';

const server = await createServer({
  root: path.resolve('resources'),
  configFile: path.resolve('vite.config.ts'),
  appType: 'custom',
  logLevel: 'silent',
  server: { middlewareMode: true },
});
after(async () => {
  await server.close();
  delete globalThis.window;
});

function browserAt(pathname) {
  const listeners = new Map();
  const location = {
    href: `http://app.test${pathname}`,
    origin: 'http://app.test',
    pathname,
    search: '',
    hash: '',
    assign() {},
  };
  const update = (url) => {
    const next = new URL(url ?? location.href, location.href);
    location.href = next.href;
    location.pathname = next.pathname;
    location.search = next.search;
    location.hash = next.hash;
  };
  const history = {
    state: null,
    pushState(data, _unused, url) {
      this.state = data;
      update(url);
    },
    replaceState(data, _unused, url) {
      this.state = data;
      update(url);
    },
  };
  return {
    location,
    history,
    scrollTo() {},
    addEventListener(type, listener) {
      const entries = listeners.get(type) ?? new Set();
      entries.add(listener);
      listeners.set(type, entries);
    },
    removeEventListener(type, listener) {
      listeners.get(type)?.delete(listener);
    },
    dispatchEvent(event) {
      for (const listener of [...(listeners.get(event.type) ?? [])]) listener(event);
    },
  };
}

const { navigate, useRoute } = await server.ssrLoadModule('/lib/router.tsx');

function Redirect({ direct }) {
  useEffect(() => {
    if (direct) {
      navigate('/app/settings', { replace: true });
      return;
    }
    // Reproduce the old redirect: an effect can run before the parent's
    // subscription, and a synthetic event is not guaranteed to be observed.
    window.history.replaceState({}, '', '/app/settings');
    window.dispatchEvent({ type: 'popstate' });
  }, [direct]);
  return null;
}

function RouteProbe({ direct = false }) {
  const [path] = useRoute();
  return React.createElement(
    React.Fragment,
    null,
    React.createElement('span', { id: 'path' }, path),
    path === '/app/legacy' ? React.createElement(Redirect, { direct }) : null,
  );
}

function renderedPath(renderer) {
  return renderer.root.findByProps({ id: 'path' }).children.join('');
}

test('router reconciles early redirects and observes history writes', async () => {
  globalThis.window = browserAt('/app/legacy');
  globalThis.IS_REACT_ACT_ENVIRONMENT = true;

  let renderer;
  await act(async () => {
    renderer = TestRenderer.create(React.createElement(RouteProbe));
  });
  assert.equal(window.location.pathname, '/app/settings');
  assert.equal(renderedPath(renderer), '/app/settings');
  await act(async () => renderer.unmount());

  window.history.replaceState({}, '', '/app/legacy');
  await act(async () => {
    renderer = TestRenderer.create(React.createElement(RouteProbe, { direct: true }));
  });
  assert.equal(window.location.pathname, '/app/settings');
  assert.equal(renderedPath(renderer), '/app/settings');
  await act(async () => renderer.unmount());

  window.history.replaceState({}, '', '/');
  await act(async () => {
    renderer = TestRenderer.create(React.createElement(RouteProbe));
  });
  await act(async () => {
    // SPA widgets may write history without popstate.
    window.history.pushState({ spa: true }, '', '/app');
  });
  assert.equal(renderedPath(renderer), '/app');

  await act(async () => navigate('/app/settings', { replace: true }));
  assert.equal(window.location.pathname, '/app/settings');
  assert.equal(renderedPath(renderer), '/app/settings');
  await act(async () => renderer.unmount());
  delete globalThis.IS_REACT_ACT_ENVIRONMENT;
});
