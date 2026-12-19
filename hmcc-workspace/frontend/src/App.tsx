import { useEffect, useMemo, useState } from 'react';
import type { BootstrapCapabilities, BootstrapData } from './lib/api';
import LibraryPage from './pages/LibraryPage';
import EventsPage from './pages/EventsPage';
import ReviewPage from './pages/ReviewPage';
import PeoplePage from './pages/PeoplePage';
import ActionsPage from './pages/ActionsPage';
import JobsPage from './pages/JobsPage';

export interface NavItem {
  id: string;
  label: string;
}

export type AppPage = 'library' | 'review' | 'people' | 'actions' | 'jobs';

export interface AppRoute {
  page: AppPage;
  eventId?: number;
  batchId?: number;
}

export function buildNavItems(capabilities: BootstrapCapabilities): NavItem[] {
  const items: NavItem[] = [];
  if (capabilities.library) {
    items.push({ id: 'library', label: 'Library' });
  }
  if (capabilities.review) {
    items.push({ id: 'review', label: 'Review' });
  }
  if (capabilities.people) {
    items.push({ id: 'people', label: 'People' });
  }
  if (capabilities.actions) {
    items.push({ id: 'actions', label: 'Actions' });
  }
  if (capabilities.jobs) {
    items.push({ id: 'jobs', label: 'Jobs' });
  }
  return items;
}

function parsePositiveInt(value: string | null | undefined): number | undefined {
  if (!value || !/^\d+$/.test(value)) {
    return undefined;
  }
  const parsed = Number(value);
  return parsed > 0 ? parsed : undefined;
}

export function parseHashRoute(hash: string): AppRoute {
  const cleaned = hash.replace(/^#/, '').replace(/^\/+/, '');
  const [pathPart, queryPart] = cleaned.split('?');
  const parts = pathPart.split('/').filter(Boolean);
  const page = parts[0];
  if (page === 'review') {
    const params = new URLSearchParams(queryPart ?? '');
    let eventId: number | undefined;
    let batchId: number | undefined;
    if (parts[1] === 'event') {
      eventId = parsePositiveInt(parts[2]);
    }
    if (parts[3] === 'batch') {
      batchId = parsePositiveInt(parts[4]);
    }
    if (eventId === undefined) {
      eventId = parsePositiveInt(params.get('event'));
    }
    if (batchId === undefined) {
      batchId = parsePositiveInt(params.get('batch'));
    }
    const route: AppRoute = { page: 'review' };
    if (eventId !== undefined) {
      route.eventId = eventId;
    }
    if (batchId !== undefined) {
      route.batchId = batchId;
    }
    return route;
  }
  if (page === 'library' || page === 'people' || page === 'actions' || page === 'jobs') {
    return { page };
  }
  return { page: 'library' };
}

function routeFromHash(): AppRoute {
  if (typeof window === 'undefined') {
    return { page: 'library' };
  }
  return parseHashRoute(window.location.hash);
}

interface AppProps {
  bootstrap?: BootstrapData | null;
}

export default function App({ bootstrap = null }: AppProps) {
  const capabilities: BootstrapCapabilities = bootstrap?.capabilities ?? {
    library: false,
    review: false,
    people: false,
    actions: false,
    jobs: false,
  };
  const navItems = useMemo(() => buildNavItems(capabilities), [capabilities]);
  const user = bootstrap?.user;
  const [route, setRoute] = useState<AppRoute>(() => routeFromHash());

  useEffect(() => {
    function onHashChange() {
      setRoute(routeFromHash());
    }
    window.addEventListener('hashchange', onHashChange);
    return () => window.removeEventListener('hashchange', onHashChange);
  }, []);

  return (
    <div className="hmcc-shell">
      <header className="hmcc-header">
        <span className="hmcc-brand">HMCC Workspace</span>
        {user ? (
          <span className="hmcc-user">{user.fullname || user.username}</span>
        ) : null}
      </header>
      <nav className="hmcc-nav" aria-label="Primary">
        {navItems.map((item) => (
          <a
            key={item.id}
            className={`hmcc-nav-item${route.page === item.id ? ' hmcc-nav-item-active' : ''}`}
            href={`#${item.id}`}
          >
            {item.label}
          </a>
        ))}
      </nav>
      <main className="hmcc-main">
        {route.page === 'library' && capabilities.library ? (
          <LibraryPage bootstrap={bootstrap} />
        ) : route.page === 'review' && capabilities.review ? (
          route.eventId !== undefined ? (
            <ReviewPage
              bootstrap={bootstrap}
              eventId={route.eventId}
              batchId={route.batchId ?? null}
            />
          ) : (
            <EventsPage bootstrap={bootstrap} />
          )
        ) : route.page === 'people' && capabilities.people ? (
          <PeoplePage bootstrap={bootstrap} />
        ) : route.page === 'actions' ? (
          <ActionsPage bootstrap={bootstrap} />
        ) : route.page === 'jobs' && capabilities.jobs ? (
          <JobsPage bootstrap={bootstrap} />
        ) : (
          <p className="hmcc-placeholder">Select a workspace.</p>
        )}
      </main>
    </div>
  );
}
