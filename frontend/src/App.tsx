import React, { useCallback, useEffect, useRef, useState } from 'react';
import { useAuth } from './context/AuthContext';
import { AppLayout, NAV_ITEMS } from './components/Layout/AppLayout';
import { NoticeData } from './components/Common/Notice';
import { AuthPage } from './pages/auth/AuthPage';
import { DashboardPage } from './pages/dashboard/DashboardPage';
import { RoomsPage } from './pages/rooms/RoomsPage';
import { LeasesPage } from './pages/leases/LeasesPage';
import { InquiriesPage } from './pages/inquiries/InquiriesPage';
import { BillingPage } from './pages/billing/BillingPage';
import { AccountsPage } from './pages/accounts/AccountsPage';
import { ActivityPage } from './pages/activity/ActivityPage';
import { ProfilePage } from './pages/profile/ProfilePage';
import { ResetPasswordPage } from './pages/auth/ResetPasswordPage';
import { MaintenancePage } from './pages/maintenance/MaintenancePage';
import { MessagesPage } from './pages/messages/MessagesPage';
import { ReviewsPage } from './pages/reviews/ReviewsPage';
import { NotificationsPage } from './pages/notifications/NotificationsPage';
import { ReportsPage } from './pages/reports/ReportsPage';

const APP_PAGE_IDS = new Set([
  'dashboard', 'accounts', 'rooms', 'leases', 'inquiries', 'billing', 'reports',
  'maintenance', 'messages', 'reviews', 'activity', 'profile', 'notifications',
]);

function pageFromLocation(): string | null {
  const match = window.location.pathname.match(/^\/app\/([^/]+)\/?$/);
  return match && APP_PAGE_IDS.has(match[1]) ? match[1] : null;
}

function appPagePath(pageId: string, rentalSection?: 'rental' | 'applications', reviewRoomId?: number | null): string {
  const params = new URLSearchParams();
  if (pageId === 'leases' && rentalSection === 'applications') params.set('section', 'applications');
  if (pageId === 'rooms' && reviewRoomId) params.set('review_room_id', String(reviewRoomId));
  const query = params.size ? `?${params.toString()}` : '';
  return `/app/${pageId}${query}`;
}

export const App: React.FC = () => {
  const { user, isLoading, logout } = useAuth();
  const logoutRef = useRef(logout);
  logoutRef.current = logout;
  const [currentPage, setCurrentPage] = useState<string>(() => pageFromLocation() || 'dashboard');
  const [tenantRentalSection, setTenantRentalSection] = useState<'rental' | 'applications'>(() =>
    new URLSearchParams(window.location.search).get('section') === 'applications' ? 'applications' : 'rental'
  );
  const [reviewRoomId, setReviewRoomId] = useState<number | null>(() => {
    const value = Number(new URLSearchParams(window.location.search).get('review_room_id'));
    return Number.isInteger(value) && value > 0 ? value : null;
  });
  const [messageLeaseId, setMessageLeaseId] = useState<number | null>(null);
  const [isResetRoute, setIsResetRoute] = useState(window.location.pathname === '/reset-password');
  const [notice, setNotice] = useState<NoticeData | null>(null);
  const noticeTimer = useRef<number | null>(null);

  const authResolutionComplete = useRef(false);
  const previousAuthKey = useRef<string | null>(null);
  useEffect(() => {
    if (isLoading) return;
    const authKey = user ? `${user.id}:${user.role}` : null;

    // Preserve a valid deep link on a normal refresh, but reset page state when
    // signing in as a different account or ending the current session.
    if (!authResolutionComplete.current) {
      authResolutionComplete.current = true;
      previousAuthKey.current = authKey;
      if (user) {
        const initialPage = pageFromLocation();
        const allowed = initialPage === 'profile' || initialPage === 'notifications'
          || NAV_ITEMS.some((item) => item.id === initialPage && item.roles.includes(user.role));
        if (initialPage && allowed) {
          setCurrentPage(initialPage);
        } else {
          setCurrentPage('dashboard');
          window.history.replaceState({}, '', appPagePath('dashboard'));
        }
      }
      return;
    }

    if (previousAuthKey.current === authKey) return;
    previousAuthKey.current = authKey;
    setCurrentPage('dashboard');
    setTenantRentalSection('rental');
    setMessageLeaseId(null);
    if (user) window.history.replaceState({}, '', appPagePath('dashboard'));
  }, [user?.id, user?.role, isLoading]);

  useEffect(() => {
    const syncLocation = () => {
      const pathname = window.location.pathname.replace(/\/+$/, '') || '/';
      setIsResetRoute(pathname === '/reset-password');
      if (!user || pathname === '/reset-password') return;

      const pageId = pageFromLocation();
      const allowed = pageId === 'profile' || pageId === 'notifications'
        || NAV_ITEMS.some((item) => item.id === pageId && item.roles.includes(user.role));
      if (!pageId || !allowed) {
        setCurrentPage('dashboard');
        setTenantRentalSection('rental');
        window.history.replaceState({}, '', appPagePath('dashboard'));
        return;
      }

      setCurrentPage(pageId);
      setTenantRentalSection(pageId === 'leases' && new URLSearchParams(window.location.search).get('section') === 'applications' ? 'applications' : 'rental');
      const requestedRoom = Number(new URLSearchParams(window.location.search).get('review_room_id'));
      setReviewRoomId(pageId === 'rooms' && Number.isInteger(requestedRoom) && requestedRoom > 0 ? requestedRoom : null);
      setMessageLeaseId(null);
    };
    window.addEventListener('popstate', syncLocation);
    return () => window.removeEventListener('popstate', syncLocation);
  }, [user?.id, user?.role]);

  const announce = useCallback(
    (message: string, kind: 'success' | 'error' | 'warning' | 'info' = 'success') => {
      if (noticeTimer.current !== null) window.clearTimeout(noticeTimer.current);
      setNotice({ message, kind });
      noticeTimer.current = window.setTimeout(() => {
        setNotice(null);
        noticeTimer.current = null;
      }, 5000);
    },
    []
  );

  useEffect(() => () => {
    if (noticeTimer.current !== null) window.clearTimeout(noticeTimer.current);
  }, []);

  useEffect(() => {
    if (!user) return;
    let timeoutId = 0;
    const resetIdleTimer = () => {
      window.clearTimeout(timeoutId);
      timeoutId = window.setTimeout(() => { void logoutRef.current(); }, 30 * 60 * 1000);
    };
    const activityEvents: (keyof WindowEventMap)[] = ['pointerdown', 'keydown', 'mousemove', 'touchstart'];
    activityEvents.forEach((eventName) => window.addEventListener(eventName, resetIdleTimer, { passive: true }));
    resetIdleTimer();
    return () => {
      window.clearTimeout(timeoutId);
      activityEvents.forEach((eventName) => window.removeEventListener(eventName, resetIdleTimer));
    };
  }, [user]);

  if (isLoading) {
    return (
      <div className="loading-state" style={{ minHeight: '100vh' }}>
        <div className="spinner" aria-hidden="true"></div>
        <p>Connecting to BoardEase…</p>
      </div>
    );
  }

  if (isResetRoute) return <ResetPasswordPage onComplete={() => { window.history.replaceState({}, '', '/login?password_reset=1'); setIsResetRoute(false); }} />;

  if (!user) {
    return <AuthPage onSuccessNotice={(msg) => announce(msg, 'success')} />;
  }

  const navigateToPage = (pageId: string, options?: { reviewRoomId?: number }) => {
    let destination = pageId;
    let rentalSection: 'rental' | 'applications' = 'rental';
    if (user.role === 'tenant' && pageId === 'inquiries') {
      destination = 'leases';
      rentalSection = 'applications';
    }
    if (user.role === 'admin' && ['leases', 'billing'].includes(pageId)) {
      destination = 'reports';
    }
    if (user.role === 'admin' && pageId === 'inquiries') {
      destination = 'dashboard';
    }
    if (user.role === 'tenant' && pageId === 'leases') rentalSection = 'rental';
    const requestedReviewRoomId = destination === 'rooms' ? options?.reviewRoomId ?? null : null;
    const isCommonPage = destination === 'profile' || destination === 'notifications';
    const isAllowedPage = NAV_ITEMS.some((item) => item.id === destination && item.roles.includes(user.role));
    if (!isCommonPage && !isAllowedPage) destination = 'dashboard';

    setCurrentPage(destination);
    if (destination === 'leases') setTenantRentalSection(rentalSection);
    setReviewRoomId(requestedReviewRoomId);
    const target = appPagePath(destination, rentalSection, requestedReviewRoomId);
    if (`${window.location.pathname}${window.location.search}` !== target) {
      window.history.pushState({}, '', target);
    }
  };

  const contactLandlord = (leaseId: number) => {
    setMessageLeaseId(leaseId);
    navigateToPage('messages');
  };

  const allowedNav = NAV_ITEMS.filter((item) => item.roles.includes(user.role));
  const activePageId = currentPage === 'profile' || currentPage === 'notifications' || allowedNav.some((item) => item.id === currentPage)
    ? currentPage
    : 'dashboard';

  return (
    <AppLayout
      currentPage={activePageId}
      onNavigate={navigateToPage}
      notice={notice}
      onDismissNotice={() => setNotice(null)}
      onNewNotification={announce}
    >
      {activePageId === 'dashboard' && <DashboardPage onNavigate={navigateToPage} onContactLandlord={contactLandlord} announce={announce} />}
      {activePageId === 'rooms' && <RoomsPage announce={announce} onNavigate={navigateToPage} initialReviewRoomId={reviewRoomId} />}
      {activePageId === 'leases' && user.role === 'tenant' ? (
        <div className="tenant-rental-page">
          <nav className="tenant-rental-tabs" aria-label="My rental sections">
            <button type="button" aria-current={tenantRentalSection === 'rental' ? 'page' : undefined} className={tenantRentalSection === 'rental' ? 'active' : ''} onClick={() => setTenantRentalSection('rental')}>
              Current Rental &amp; Lease
            </button>
            <button type="button" aria-current={tenantRentalSection === 'applications' ? 'page' : undefined} className={tenantRentalSection === 'applications' ? 'active' : ''} onClick={() => setTenantRentalSection('applications')}>
              My Applications
            </button>
          </nav>
          {tenantRentalSection === 'applications' ? <InquiriesPage announce={announce} onOpenLease={() => navigateToPage('leases')} /> : <LeasesPage announce={announce} onNavigate={navigateToPage} />}
        </div>
      ) : activePageId === 'leases' ? <LeasesPage announce={announce} onNavigate={navigateToPage} /> : null}
      {activePageId === 'inquiries' && user.role !== 'tenant' && <InquiriesPage announce={announce} />}
      {activePageId === 'billing' && <BillingPage announce={announce} />}
      {activePageId === 'maintenance' && <MaintenancePage announce={announce} />}
      {activePageId === 'messages' && <MessagesPage announce={announce} initialLeaseId={messageLeaseId} onInitialConversationHandled={() => setMessageLeaseId(null)} />}
      {activePageId === 'reviews' && <ReviewsPage announce={announce} />}
      {activePageId === 'notifications' && <NotificationsPage announce={announce} onNavigate={navigateToPage} />}
      {activePageId === 'reports' && <ReportsPage onNavigate={navigateToPage} />}
      {activePageId === 'accounts' && <AccountsPage announce={announce} />}
      {activePageId === 'activity' && <ActivityPage />}
      {activePageId === 'profile' && <ProfilePage announce={announce} />}
    </AppLayout>
  );
};

