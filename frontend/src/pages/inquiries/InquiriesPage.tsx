import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { useAuth } from '../../context/AuthContext';
import { api, fetchAll, formatMoney, getTodayDateString } from '../../api/client';
import { Inquiry } from '../../types';
import { StatusBadge } from '../../components/Common/StatusBadge';
import { LoadingState, EmptyState, ErrorState } from '../../components/Common/States';
import { Field } from '../../components/Common/Field';
import { Modal } from '../../components/Common/Modal';
import { formatBusinessDate, formatBusinessDateTime } from '../../utils/date';
import { formatSpaceIdentifier } from '../../utils/roomTerminology';

interface InquiriesPageProps {
  announce: (message: string, kind?: 'success' | 'error' | 'warning' | 'info') => void;
  onOpenLease?: () => void;
}

export const InquiriesPage: React.FC<InquiriesPageProps> = ({ announce, onOpenLease }) => {
  const { user } = useAuth();
  const canManage = user?.role === 'landlord' || user?.role === 'staff';
  const isAdmin = user?.role === 'admin';

  const [inquiries, setInquiries] = useState<Inquiry[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [processingId, setProcessingId] = useState<number | null>(null);
  const [searchTerm, setSearchTerm] = useState('');
  const [statusFilter, setStatusFilter] = useState('all');
  const [roomFilter, setRoomFilter] = useState('all');
  const [statusCategory, setStatusCategory] = useState('all');
  const [approvalInquiry, setApprovalInquiry] = useState<Inquiry | null>(null);
  const [approvalRent, setApprovalRent] = useState('');
  const [approvalStartDate, setApprovalStartDate] = useState(getTodayDateString());
  const [approvalEndDate, setApprovalEndDate] = useState('');
  const [savingApproval, setSavingApproval] = useState(false);

  const loadInquiries = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const data = await fetchAll<Inquiry>('/inquiries');
      setInquiries(data);
    } catch (err: any) {
      setError(err.message || 'Failed to load room requests.');
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    loadInquiries();
  }, [loadInquiries]);

  const statusCounts = useMemo(() => {
    const counts: Record<string, number> = { all: inquiries.length };
    inquiries.forEach((inquiry) => {
      const status = inquiry.status.toLowerCase();
      counts[status] = (counts[status] || 0) + 1;
    });
    return counts;
  }, [inquiries]);

  const roomOptions = useMemo(() => {
    const uniqueRooms = new Map<number, Inquiry['room']>();
    inquiries.forEach((inquiry) => {
      if (inquiry.room) uniqueRooms.set(inquiry.room_id, inquiry.room);
    });
    return [...uniqueRooms.entries()].sort(([, first], [, second]) =>
      (first?.title || first?.room_number || '').localeCompare(second?.title || second?.room_number || '')
    );
  }, [inquiries]);

  const filteredInquiries = useMemo(() => {
    const query = searchTerm.trim().toLocaleLowerCase();
    return inquiries.filter((inquiry) => {
      const status = inquiry.status.toLowerCase();
      const roomName = inquiry.room?.title || '';
      const roomNumber = inquiry.room?.room_number || '';
      const searchable = [
        inquiry.tenant?.name,
        inquiry.tenant?.email,
        inquiry.tenant?.phone,
        roomName,
        roomNumber,
        inquiry.room?.location,
        inquiry.message,
        inquiry.decision_reason,
      ].filter(Boolean).join(' ').toLocaleLowerCase();

      return (!query || searchable.includes(query))
        && (statusFilter === 'all' || status === statusFilter)
        && (roomFilter === 'all' || String(inquiry.room_id) === roomFilter)
        && (statusCategory === 'all' || status === statusCategory);
    });
  }, [inquiries, roomFilter, searchTerm, statusCategory, statusFilter]);

  const openApproval = (inquiry: Inquiry) => {
    setApprovalInquiry(inquiry);
    setApprovalRent(String(inquiry.room?.price ?? ''));
    setApprovalStartDate(inquiry.desired_start_date || getTodayDateString());
    setApprovalEndDate(inquiry.desired_end_date || '');
  };

  const handleDecision = async (inquiry: Inquiry, action: 'approve' | 'reject') => {
    if (action === 'approve') {
      openApproval(inquiry);
      return;
    }
    if (!window.confirm(`Decline request from ${inquiry.tenant?.name || 'tenant'}?`)) return;
    setProcessingId(inquiry.id);
    try {
      await api(`/inquiries/${inquiry.id}/reject`, { method: 'POST' });
      announce('Request has been declined.');
      await loadInquiries();
    } catch (err: any) {
      announce(err.message || 'Action could not be completed.', 'error');
    } finally {
      setProcessingId(null);
    }
  };

  const submitApproval = async (event: React.FormEvent) => {
    event.preventDefault();
    if (!approvalInquiry) return;
    if (approvalEndDate && approvalEndDate <= approvalStartDate) {
      announce('The lease end date must be later than its start date.', 'error');
      return;
    }

    setSavingApproval(true);
    setProcessingId(approvalInquiry.id);
    try {
      await api(`/inquiries/${approvalInquiry.id}/approve`, { method: 'POST', body: {
        monthly_rent: Number(approvalRent),
        start_date: approvalStartDate,
        end_date: approvalEndDate || null,
      } });
      announce('Lease prepared and sent to the tenant for review.');
      setApprovalInquiry(null);
      await loadInquiries();
    } catch (err: any) {
      announce(err.message || 'Could not prepare the lease.', 'error');
    } finally {
      setSavingApproval(false);
      setProcessingId(null);
    }
  };

  return (
    <div className="inquiries-page">
      <div className="welcome-block">
        <div>
          <h2>{canManage ? 'Applications for My Rooms' : isAdmin ? 'Application Oversight' : 'My Rental Requests'}</h2>
          <p className="muted">
            {canManage
              ? 'Review each request, confirm the rent and lease dates, then send the lease for tenant acceptance.'
              : isAdmin ? 'Review application status across the platform.' : 'Track your requests and review lease terms when your landlord prepares them.'}
          </p>
        </div>
      </div>

      {loading ? (
        <LoadingState message="Loading requests…" />
      ) : error ? (
        <ErrorState error={error} retry={loadInquiries} />
      ) : inquiries.length === 0 ? (
        <EmptyState
          title="No room requests"
          message={
            canManage
              ? 'There are currently no incoming rental requests from tenants.'
              : "You haven't submitted any room requests yet. Check the Rooms page to find an available room!"
          }
        />
      ) : (
        <>
          <div className="request-controls" aria-label="Filter room requests">
            <label className="request-search-field">
              <span>Search requests</span>
              <input
                type="search"
                value={searchTerm}
                onChange={(event) => setSearchTerm(event.target.value)}
                placeholder="Tenant, room, number, or request details"
                aria-label="Search by tenant, room, or request details"
              />
            </label>
            <label>
              <span>Status</span>
              <select value={statusFilter} onChange={(event) => setStatusFilter(event.target.value)}>
                <option value="all">All statuses</option>
                <option value="pending">Pending</option>
                <option value="approved">Awaiting tenant acceptance</option>
                <option value="rejected">Rejected</option>
                <option value="converted">Completed</option>
              </select>
            </label>
            <label>
              <span>Room</span>
              <select value={roomFilter} onChange={(event) => setRoomFilter(event.target.value)}>
                <option value="all">All rooms</option>
                {roomOptions.map(([roomId, room]) => (
                  <option key={roomId} value={roomId}>
                    {room?.title || 'Room'}{room?.room_number ? ` · ${room.room_number}` : ''}
                  </option>
                ))}
              </select>
            </label>
          </div>

          <div className="request-status-tabs" role="tablist" aria-label="Request status categories">
            {[
              ['all', 'All'],
              ['pending', 'Pending'],
              ['approved', 'Awaiting acceptance'],
              ['rejected', 'Rejected'],
              ['converted', 'Completed'],
            ].map(([value, label]) => (
              <button
                key={value}
                type="button"
                role="tab"
                aria-selected={statusCategory === value}
                className={statusCategory === value ? 'active' : ''}
                onClick={() => setStatusCategory(value)}
              >
                {label}<span>{statusCounts[value] || 0}</span>
              </button>
            ))}
          </div>

          {filteredInquiries.length === 0 ? (
            <div className="request-empty-filtered" role="status">
              <strong>No requests match these filters.</strong>
              <span>Try another status, room, or search term.</span>
              <button type="button" className="button secondary sm" onClick={() => {
                setSearchTerm(''); setStatusFilter('all'); setRoomFilter('all'); setStatusCategory('all');
              }}>Clear filters</button>
            </div>
          ) : <div className="request-list">
          {filteredInquiries.map((inquiry) => {
            const isPending = inquiry.status.toLowerCase() === 'pending';
            const leaseReady = inquiry.status.toLowerCase() === 'approved' && Boolean(inquiry.lease_id);
            const offerPending = inquiry.status.toLowerCase() === 'approved' && !leaseReady && Boolean(inquiry.offer_expires_at && new Date(inquiry.offer_expires_at) > new Date());
            const isProcessing = processingId === inquiry.id;
            const roomLabel = inquiry.room?.title || (inquiry.room?.room_number ? formatSpaceIdentifier(inquiry.room.room_number) : 'Requested rental space');
            const statusLabel = leaseReady ? 'Awaiting Tenant Acceptance' : offerPending ? 'Offer Sent' : inquiry.status;

            return (
              <article key={inquiry.id} className="request-card">
                <div className="request-card-info">
                  <div className="row-heading">
                    <h3>
                      {roomLabel}
                    </h3>
                    <StatusBadge status={statusLabel} />
                  </div>

                  <p className="muted">
                    {inquiry.room?.room_number ? `${formatSpaceIdentifier(inquiry.room.room_number)} · ` : ''}{inquiry.room?.location || 'Location not listed'} ·{' '}
                    <strong>{formatMoney(inquiry.room?.price)}</strong> / month
                  </p>

                  {inquiry.message && (
                    <div className="inquiry-message">
                      <p>"{inquiry.message}"</p>
                    </div>
                  )}

                  <div className="inquiry-meta">
                    {user?.role !== 'tenant' && <small>
                      <strong>Tenant:</strong> {inquiry.tenant?.name} ({inquiry.tenant?.email}
                      {inquiry.tenant?.phone ? ` · ${inquiry.tenant.phone}` : ''})
                    </small>}
                    {inquiry.created_at && (
                      <small className="date-sub">
                        Application date: {formatBusinessDate(inquiry.created_at)}
                      </small>
                    )}
                    {offerPending && <small className="date-sub">Offer expires: {formatBusinessDateTime(inquiry.offer_expires_at)}</small>}
                    {inquiry.decision_reason && <small className="date-sub">Decision note: {inquiry.decision_reason}</small>}
                  </div>
                </div>

                {canManage && isPending && (
                  <div className="inline-actions">
                    <button
                      type="button"
                      className="button primary"
                      disabled={isProcessing}
                      onClick={() => handleDecision(inquiry, 'approve')}
                    >
                        {isProcessing ? 'Processing…' : 'Approve & Prepare Lease'}
                    </button>
                    <button
                      type="button"
                      className="button danger-outline"
                      disabled={isProcessing}
                      onClick={() => handleDecision(inquiry, 'reject')}
                    >
                      Reject Request
                    </button>
                  </div>
                )}
                {user?.role === 'tenant' && leaseReady && (
                  <div className="inline-actions">
                    <p className="muted">Your lease is ready. Review the rent and dates in My Rental before accepting. The review period ends {formatBusinessDateTime(inquiry.offer_expires_at)}.</p>
                    {onOpenLease && <button type="button" className="button primary" onClick={onOpenLease}>Review Lease in My Rental</button>}
                  </div>
                )}
                {user?.role === 'tenant' && offerPending && (
                  <div className="inline-actions">
                    <button type="button" className="button primary" disabled={isProcessing} onClick={async () => {
                      if (!window.confirm(`Accept the rental offer for ${inquiry.room?.room_number ? formatSpaceIdentifier(inquiry.room.room_number) : 'this rental space'}? Your landlord will prepare the lease terms for your review.`)) return;
                      setProcessingId(inquiry.id);
                      try { await api(`/inquiries/${inquiry.id}/accept`, { method: 'POST' }); announce('Offer accepted. Your landlord will prepare the lease terms for review.'); await loadInquiries(); }
                      catch (err: any) { announce(err.message || 'Could not accept offer.', 'error'); }
                      finally { setProcessingId(null); }
                    }}>Accept Offer</button>
                    <button type="button" className="button secondary" disabled={isProcessing} onClick={async () => {
                      if (!window.confirm('Decline this room offer? The room will become available to other applicants.')) return;
                      setProcessingId(inquiry.id);
                      try { await api(`/inquiries/${inquiry.id}/decline`, { method: 'POST' }); announce('Offer declined.'); await loadInquiries(); }
                      catch (err: any) { announce(err.message || 'Could not decline offer.', 'error'); }
                      finally { setProcessingId(null); }
                    }}>Decline Offer</button>
                  </div>
                )}
              </article>
            );
          })}
        </div>}
        </>
      )}
      <Modal isOpen={Boolean(approvalInquiry)} onClose={() => { if (!savingApproval) setApprovalInquiry(null); }} title="Approve request & prepare lease" maxWidth="620px">
        {approvalInquiry && <form className="form-grid" onSubmit={submitApproval}>
          <p className="muted">Confirm the rental terms for {approvalInquiry.tenant?.name || 'this tenant'} in {approvalInquiry.room?.title || 'this room'}. The room will be held while the tenant reviews the lease.</p>
          <Field label="Monthly rent (PHP)" required><input type="number" min="0.01" step="0.01" value={approvalRent} onChange={(event) => setApprovalRent(event.target.value)} required /></Field>
          <Field label="Lease start date" required hint={approvalInquiry.desired_start_date ? `Tenant requested ${approvalInquiry.desired_start_date}. You may confirm another date.` : undefined}><input type="date" value={approvalStartDate} onChange={(event) => setApprovalStartDate(event.target.value)} required /></Field>
          <Field label="Lease end date" hint="Leave blank for an open-ended lease."><input type="date" min={approvalStartDate} value={approvalEndDate} onChange={(event) => setApprovalEndDate(event.target.value)} /></Field>
          <div className="notice notice-info">The tenant will review the complete lease and explicitly accept these terms. Acceptance activates the lease; no second landlord activation is needed.</div>
          <div className="form-actions"><button type="submit" className="button primary" disabled={savingApproval || !approvalRent || !approvalStartDate}>{savingApproval ? 'Preparing lease…' : 'Approve & Send Lease'}</button><button type="button" className="button secondary" disabled={savingApproval} onClick={() => setApprovalInquiry(null)}>Cancel</button></div>
        </form>}
      </Modal>
    </div>
  );
};

