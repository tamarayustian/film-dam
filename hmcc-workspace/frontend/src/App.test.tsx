import { afterEach, describe, it, expect, vi } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import App, { buildNavItems, parseHashRoute } from './App';
import type { BootstrapCapabilities, BootstrapData } from './lib/api';

vi.mock('./pages/ReviewPage', () => ({
  default: ({ eventId, batchId }: { eventId?: number; batchId?: number }) => (
    <div data-testid="review-page-stub">
      Review {eventId ?? 'none'} {batchId ?? 'no-batch'}
    </div>
  ),
}));

vi.mock('./pages/ActionsPage', () => ({
  default: () => <div data-testid="actions-page-stub">Actions workspace</div>,
}));

vi.mock('./pages/JobsPage', () => ({
  default: () => <div data-testid="jobs-page-stub">Jobs workspace</div>,
}));

afterEach(() => {
  cleanup();
  window.location.hash = '';
});

function bootstrapWith(capabilities: BootstrapCapabilities): BootstrapData {
  return {
    user: { ref: 1, username: 'admin', fullname: 'Admin user' },
    csrf_token: 'csrf-token',
    base_url: 'http://localhost:8082',
    plugin_url: '/plugins/hmcc_workspace',
    capabilities,
    field_ids: {
      person_field: 29,
      action_field: 0,
      view_title_field: 8,
      filename_field: 51,
    },
  };
}

describe('App shell', () => {
  it('renders Library, Review, People, Actions nav items for all capabilities', () => {
    render(
      <App
        bootstrap={bootstrapWith({
          library: true,
          review: true,
          people: true,
          actions: true,
        })}
      />,
    );

    expect(screen.getByText('Library')).toBeInTheDocument();
    expect(screen.getByText('Review')).toBeInTheDocument();
    expect(screen.getByText('People')).toBeInTheDocument();
    expect(screen.getByText('Actions')).toBeInTheDocument();
  });

  it('routes #review/event/<id> to the Review workspace', () => {
    expect(parseHashRoute('#review/event/7')).toEqual({ page: 'review', eventId: 7 });
    expect(parseHashRoute('#review/event/7/batch/55')).toEqual({
      page: 'review',
      eventId: 7,
      batchId: 55,
    });
    expect(parseHashRoute('#review')).toEqual({ page: 'review' });
    expect(parseHashRoute('#nonsense')).toEqual({ page: 'library' });

    window.location.hash = '#review/event/7/batch/55';
    render(
      <App
        bootstrap={bootstrapWith({
          library: true,
          review: true,
          people: false,
          actions: false,
        })}
      />,
    );
    expect(screen.getByTestId('review-page-stub')).toHaveTextContent('Review 7 55');
  });

  it('routes #actions to the Actions workspace with the nav item active', () => {
    expect(parseHashRoute('#actions')).toEqual({ page: 'actions' });
    window.location.hash = '#actions';
    render(
      <App
        bootstrap={bootstrapWith({
          library: true,
          review: true,
          people: true,
          actions: true,
        })}
      />,
    );
    expect(screen.getByTestId('actions-page-stub')).toBeInTheDocument();
    const actionsLink = screen.getByRole('link', { name: 'Actions' });
    expect(actionsLink).toHaveClass('hmcc-nav-item-active');
  });

  it('hides Review for a viewer without hmcc_review', () => {
    render(
      <App
        bootstrap={bootstrapWith({
          library: true,
          review: false,
          people: false,
          actions: false,
        })}
      />,
    );

    expect(screen.getByText('Library')).toBeInTheDocument();
    expect(screen.queryByText('Review')).not.toBeInTheDocument();
    expect(screen.queryByText('Jobs')).not.toBeInTheDocument();
  });

  it('hides the Library nav item and route when the library capability is unavailable', () => {
    render(
      <App
        bootstrap={bootstrapWith({
          library: false,
          review: true,
          people: false,
          actions: false,
        })}
      />,
    );
    expect(screen.queryByRole('link', { name: 'Library' })).not.toBeInTheDocument();
    expect(screen.getByText(/select a workspace/i)).toBeInTheDocument();
  });

  it('shows Jobs only with the jobs capability and routes #jobs to the Jobs page', () => {
    expect(parseHashRoute('#jobs')).toEqual({ page: 'jobs' });

    const { unmount } = render(
      <App
        bootstrap={bootstrapWith({
          library: true,
          review: true,
          people: true,
          actions: true,
          jobs: true,
        })}
      />,
    );
    expect(screen.getByRole('link', { name: 'Jobs' })).toBeInTheDocument();
    unmount();

    render(
      <App
        bootstrap={bootstrapWith({
          library: true,
          review: true,
          people: true,
          actions: true,
          jobs: false,
        })}
      />,
    );
    expect(screen.queryByRole('link', { name: 'Jobs' })).not.toBeInTheDocument();
  });

  it('routes #jobs with capability and falls back to placeholder without it', () => {
    window.location.hash = '#jobs';
    const { unmount } = render(
      <App
        bootstrap={bootstrapWith({
          library: true,
          review: true,
          people: true,
          actions: true,
          jobs: true,
        })}
      />,
    );
    expect(screen.getByTestId('jobs-page-stub')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Jobs' })).toHaveClass('hmcc-nav-item-active');
    unmount();

    render(
      <App
        bootstrap={bootstrapWith({
          library: true,
          review: true,
          people: true,
          actions: true,
          jobs: false,
        })}
      />,
    );
    expect(screen.queryByTestId('jobs-page-stub')).not.toBeInTheDocument();
    expect(screen.getByText(/select a workspace/i)).toBeInTheDocument();
  });
});

describe('buildNavItems', () => {
  it('lists all four items when every capability is enabled', () => {
    const items = buildNavItems({
      library: true,
      review: true,
      people: true,
      actions: true,
    });
    expect(items.map((i) => i.label)).toEqual(['Library', 'Review', 'People', 'Actions']);
  });

  it('adds Jobs when the jobs capability is enabled', () => {
    const items = buildNavItems({
      library: true,
      review: true,
      people: true,
      actions: true,
      jobs: true,
    });
    expect(items.map((i) => i.label)).toEqual(['Library', 'Review', 'People', 'Actions', 'Jobs']);
  });
});
