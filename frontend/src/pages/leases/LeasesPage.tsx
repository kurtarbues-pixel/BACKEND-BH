import React, { useCallback, useEffect, useState } from 'react';
import { useAuth } from '../../context/AuthContext';
import { api, fetchAll, formatMoney, getTodayDateString, listData, getToken } from '../../api/client';
import { Lease, LeaseFormData, Room, User } from '../../types';
import { Panel } from '../../components/Common/Panel';
import { Field } from '../../components/Common/Field';
import { Modal } from '../../components/Common/Modal';
import { StatusBadge } from '../../components/Common/StatusBadge';
import { LoadingState, EmptyState, ErrorState } from '../../components/Common/States';
import { formatSpaceIdentifier } from '../../utils/roomTerminology';

interface LeasesPageProps {
  announce: (message: string, kind?: 'success' | 'error' | 'warning' | 'info') => void;
  onNavigate?: (pageId: string, options?: { reviewRoomId?: number }) => void;
}

export const LeasesPage: React.FC<LeasesPageProps> = ({ announce, onNavigate }) => {
  const { user } = useAuth();
  const canManage = user?.role !== 'tenant';

  const [leases, setLeases] = useState<Lease[]>([]);
  const [rooms, setRooms] = useState<Room[]>([]);
  const [tenants, setTenants] = useState<User[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  // Create lease modal state
  const [isModalOpen, setIsModalOpen] = useState(false);
  const [editingLease, setEditingLease] = useState<Lease | null>(null);
  const [isSaving, setIsSaving] = useState(false);
  const [selectedTenantId, setSelectedTenantId] = useState<string>('');
  const [selectedRoomId, setSelectedRoomId] = useState<string>('');
  const [startDate, setStartDate] = useState(getTodayDateString());
  const [endDate, setEndDate] = useState('');
  const [rentOverride, setRentOverride] = useState('');
  const [endingLease, setEndingLease] = useState<Lease | null>(null);
  const [damageAmount, setDamageAmount] = useState('0');
  const [damageDescription, setDamageDescription] = useState('');
  const [isEnding, setIsEnding] = useState(false);

  const loadData = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const [leaseRows, roomRows] = await Promise.all([
        fetchAll<Lease>('/leases'),
        fetchAll<Room>('/rooms?per_page=50'),
      ]);
      setLeases(leaseRows);
      setRooms(roomRows);

      if (canManage) {
        const tenantRes = await api<{ data: User[] }>('/tenants');
        setTenants(listData<User>(tenantRes));
      }
    } catch (err: any) {
      setError(err.message || 'Failed to load lease records.');
    } finally {
      setLoading(false);
    }
  }, [canManage]);

  useEffect(() => {
    loadData();
  }, [loadData]);

  const openCreateModal = () => {
    setEditingLease(null);
    setSelectedTenantId('');
    setSelectedRoomId('');
    setStartDate(getTodayDateString());
    setEndDate('');
    setRentOverride('');
    setIsModalOpen(true);
  };

  const openEditModal = (lease: Lease) => {
    setEditingLease(lease);
    setSelectedTenantId(String(lease.tenant_id));
    setSelectedRoomId(String(lease.room_id));
    setStartDate(lease.start_date || getTodayDateString());
    setEndDate(lease.end_date || '');
    setRentOverride(String(lease.monthly_rent ?? ''));
    setIsModalOpen(true);
  };

  const handleSaveLease = async (e: React.FormEvent) => {
    e.preventDefault();

    setIsSaving(true);
    try {
      if (editingLease) {
        await api(`/leases/${editingLease.id}`, {
          method: 'PATCH',
          body: {
            start_date: startDate,
            end_date: endDate.trim() ? endDate : null,
            monthly_rent: rentOverride.trim() ? Number(rentOverride) : null,
          },
        });
        announce('Lease updated successfully!');
      } else {
        if (!selectedTenantId || !selectedRoomId) {
          announce('Please select both a tenant and a room.', 'warning');
          setIsSaving(false);
          return;
        }

        const payload: LeaseFormData = {
          tenant_id: Number(selectedTenantId),
          room_id: Number(selectedRoomId),
          start_date: startDate,
          end_date: endDate.trim() ? endDate : null,
          monthly_rent: rentOverride.trim() ? Number(rentOverride) : null,
        };

        await api('/leases', {
          method: 'POST',
          body: payload,
        });
        announce('Lease created successfully! The room is now marked as occupied.');
      }
      setIsModalOpen(false);
      await loadData();
    } catch (err: any) {
      announce(err.message || (editingLease ? 'Failed to update lease.' : 'Failed to create lease.'), 'error');
    } finally {
      setIsSaving(false);
    }
  };

  const handleEndLease = (lease: Lease) => {
    setDamageAmount('0');
    setDamageDescription('');
    setEndingLease(lease);
  };

  const saveLeaseEnd = async (event: React.FormEvent) => {
    event.preventDefault();
    if (!endingLease) return;
    setIsEnding(true);
    try {
      await api(`/leases/${endingLease.id}/end`, { method: 'POST', body: {
        damages_amount: Number(damageAmount || 0),
        damage_description: damageDescription.trim() || null,
      } });
      announce('Lease ended and the room availability was updated. Any reported damage was added to billing.');
      setEndingLease(null);
      await loadData();
    } catch (err: any) {
      announce(err.message || 'Could not end the lease.', 'error');
    } finally {
      setIsEnding(false);
    }
  };

  const acceptAgreement = async (lease: Lease) => {
    if (!window.confirm(`Review the lease for ${lease.room?.room_number ? formatSpaceIdentifier(lease.room.room_number) : 'this rental space'}: ${formatMoney(lease.monthly_rent)}/month, ${lease.start_date} to ${lease.end_date || 'open-ended'}. Accepting activates the lease without another landlord approval. ${lease.start_date > getTodayDateString() ? 'The room will remain reserved until the lease start date.' : 'The room will be marked occupied.'}`)) return;
    try {
      await api(`/leases/${lease.id}/agreement/accept`, { method: 'POST', body: { agreement_accepted: true } });
      announce(lease.status === 'draft' ? lease.start_date > getTodayDateString() ? 'Lease accepted and activated. The room is reserved until its start date.' : 'Lease accepted and activated. No further landlord activation is needed.' : 'Lease agreement accepted.'); await loadData();
    } catch (err: any) { announce(err.message || 'Could not accept the lease agreement.', 'error'); }
  };

  const declineLease = async (lease: Lease) => {
    if (!lease.inquiry_id || !window.confirm('Decline this lease offer? The draft lease will be closed and the room released for other requests.')) return;
    try {
      await api(`/inquiries/${lease.inquiry_id}/decline`, { method: 'POST' });
      announce('Lease offer declined.');
      await loadData();
    } catch (err: any) { announce(err.message || 'Could not decline the lease offer.', 'error'); }
  };

  const sendDraftForAcceptance = async (lease: Lease) => {
    if (!window.confirm(`Send the completed draft for ${lease.room?.room_number ? formatSpaceIdentifier(lease.room.room_number) : 'this rental space'} to ${lease.tenant?.name || 'the tenant'} for review?`)) return;
    try {
      await api(`/leases/${lease.id}/send-for-acceptance`, { method: 'POST' });
      announce('Draft sent to the tenant for lease agreement review.'); await loadData();
    } catch (err: any) { announce(err.message || 'Could not send the draft lease.', 'error'); }
  };

  const activateDraft = async (lease: Lease) => {
    if (!window.confirm(`Complete the legacy activation for ${lease.tenant?.name || 'this tenant'} in ${lease.room?.room_number ? formatSpaceIdentifier(lease.room.room_number) : 'this rental space'}?`)) return;
    try {
      await api(`/leases/${lease.id}/activate`, { method: 'POST' });
      announce('Lease activated. Room availability now reflects its start date.'); await loadData();
    } catch (err: any) { announce(err.message || 'Could not activate the lease.', 'error'); }
  };

  const downloadAgreement = async (lease: Lease) => {
    try {
      const response = await fetch(`${import.meta.env.VITE_API_URL || '/api'}/leases/${lease.id}/agreement.pdf`, { headers: { Authorization: `Bearer ${getToken() || ''}`, Accept: 'application/pdf' } });
      if (!response.ok) throw new Error('Could not download the agreement.');
      const url = URL.createObjectURL(await response.blob()); const link = document.createElement('a');
      link.href = url; link.download = `BoardEase-Lease-Agreement-${lease.id}.pdf`; link.click(); URL.revokeObjectURL(url);
    } catch (err: any) { announce(err.message || 'Could not download the agreement.', 'error'); }
  };

  const availableRooms = rooms.filter((r) => r.status === 'available');
  const draftLeases = leases.filter((l) => l.status === 'draft');
  const activeLeases = leases.filter((l) => l.status === 'active');
  const pastLeases = leases.filter((l) => l.status !== 'active' && l.status !== 'draft');

  return (
    <div className="leases-page">
      <div className="welcome-block">
        <div>
          <h2>{canManage ? 'Tenants & Occupancy' : 'My Lease Information'}</h2>
          <p className="muted">
            {canManage
              ? 'Track active tenants, room assignments, contract dates, and lease history.'
              : 'Review your current tenancy agreement and contract terms.'}
          </p>
        </div>
        <div className="actions-cluster">
          {canManage && (
            <button type="button" className="button primary" onClick={openCreateModal}>
              + Record New Lease
            </button>
          )}
        </div>
      </div>

      {loading ? (
        <LoadingState message="Loading lease agreements…" />
      ) : error ? (
        <ErrorState error={error} retry={loadData} />
      ) : (
        <>
          <Panel
            title={`Active Leases (${activeLeases.length})`}
            description="Currently ongoing tenant contracts and occupied room units."
          >
            {activeLeases.length === 0 ? (
              <EmptyState message="No active leases found." />
            ) : (
              <div className="table-scroll">
                <table>
                  <thead>
                    <tr>
                      <th>Tenant</th>
                      <th>Rental space</th>
                      <th>Monthly Rent</th>
                      <th>Start Date</th>
                      <th>End Date</th>
                      <th>Status</th>
                      <th>{canManage ? 'Actions' : 'Agreement'}</th>
                    </tr>
                  </thead>
                  <tbody>
                    {activeLeases.map((lease) => {
                      return <tr key={lease.id}>
                        <td>
                          <strong>{lease.tenant?.name || 'Tenant'}</strong>
                          <small className="cell-sub">{lease.tenant?.email}</small>
                        </td>
                        <td>
                          {lease.room?.room_number ? formatSpaceIdentifier(lease.room.room_number) : 'Room'}
                          <small className="cell-sub">{lease.room?.title}</small>
                        </td>
                        <td>
                          <strong>{formatMoney(lease.monthly_rent)}</strong>
                          <small className="cell-sub">Outstanding: {formatMoney(lease.outstanding_balance || 0)}</small>
                        </td>
                        <td>{lease.start_date}</td>
                        <td>{lease.end_date || <span className="muted">Ongoing</span>}</td>
                        <td>
                          <StatusBadge status={lease.status === 'active' && lease.start_date > getTodayDateString() ? 'Scheduled' : lease.status} />
                        </td>
                        {canManage && (
                          <td>
                            <div style={{ display: 'flex', gap: '8px', alignItems: 'center' }}>
                              {lease.status === 'draft' && lease.agreement_status !== 'accepted' && <button
                                type="button"
                                className="button secondary sm"
                                onClick={() => openEditModal(lease)}
                              >
                                Edit
                              </button>}
                              {(lease.agreement_status === 'accepted' || lease.agreement_status === 'legacy') && lease.start_date <= getTodayDateString() && <button type="button" className="button danger-outline sm" onClick={() => handleEndLease(lease)}>End Lease</button>}
                              <button type="button" className="button secondary sm" onClick={() => void downloadAgreement(lease)}>Lease PDF</button>
                            </div>
                          </td>
                        )}
                        {!canManage && <td><div style={{ display: 'flex', gap: '8px', alignItems: 'center' }}><button type="button" className="button secondary sm" onClick={() => void downloadAgreement(lease)}>Download lease PDF</button>{lease.agreement_status === 'pending' && <button type="button" className="button primary sm" onClick={() => void acceptAgreement(lease)}>Review &amp; Accept</button>}</div></td>}
                      </tr>;
                    })}
                  </tbody>
                </table>
              </div>
            )}
          </Panel>

          <Panel
            title={`Draft Leases (${draftLeases.length})`}
            description={canManage ? 'Review or correct unaccepted terms. New approvals are sent to the tenant automatically, and tenant acceptance activates the lease.' : 'Review the rent, dates, and lease document. Accepting activates the lease without another landlord approval.'}
            className="spaced-panel"
          >
            {draftLeases.length === 0 ? <EmptyState message="No draft leases need review." /> : <div className="table-scroll">
              <table>
                <thead><tr>{canManage && <th>Tenant</th>}<th>Rental space</th><th>Monthly Rent</th><th>Lease Dates</th><th>Next Step</th><th>Actions</th></tr></thead>
                <tbody>{draftLeases.map((lease) => <tr key={lease.id}>
                  {canManage && <td><strong>{lease.tenant?.name || 'Tenant'}</strong><small className="cell-sub">{lease.tenant?.email}</small></td>}
                  <td>{lease.room?.room_number ? formatSpaceIdentifier(lease.room.room_number) : 'Room'}<small className="cell-sub">{lease.room?.title}</small></td>
                  <td>{formatMoney(lease.monthly_rent)}</td>
                  <td>{lease.start_date}<small className="cell-sub">to {lease.end_date || 'Open-ended'}</small></td>
                  <td>{lease.agreement_status === 'draft' ? (canManage ? 'Landlord review' : 'Waiting for landlord review') : lease.agreement_status === 'pending' ? (canManage ? 'Waiting for tenant acceptance' : 'Ready for your review') : lease.agreement_status === 'accepted' ? (canManage ? 'Tenant accepted · Ready to activate' : 'Accepted · Waiting for landlord activation') : lease.agreement_status}</td>
                  <td><div className="lease-actions">
                    {(canManage || lease.agreement_status !== 'draft') && <button type="button" className="button secondary sm" onClick={() => void downloadAgreement(lease)}>Lease PDF</button>}
                    {canManage && lease.agreement_status !== 'accepted' && <button type="button" className="button secondary sm" onClick={() => openEditModal(lease)}>Edit Draft</button>}
                    {user?.role === 'landlord' && lease.agreement_status === 'draft' && <button type="button" className="button primary sm" onClick={() => void sendDraftForAcceptance(lease)}>Send to Tenant</button>}
                    {!canManage && lease.agreement_status === 'pending' && <button type="button" className="button primary sm" onClick={() => void acceptAgreement(lease)}>Review &amp; Accept</button>}
                    {!canManage && lease.agreement_status === 'pending' && lease.inquiry_id && <button type="button" className="button secondary sm" onClick={() => void declineLease(lease)}>Decline Lease</button>}
                    {user?.role === 'landlord' && lease.agreement_status === 'accepted' && <button type="button" className="button secondary sm" onClick={() => void activateDraft(lease)}>Complete Legacy Activation</button>}
                  </div></td>
                </tr>)}</tbody>
              </table>
            </div>}
          </Panel>

          <Panel
            title={`Past Leases (${pastLeases.length})`}
            description="Historical records of terminated and completed leases."
            className="spaced-panel"
          >
            {pastLeases.length === 0 ? (
              <EmptyState message="No past leases recorded." />
            ) : (
              <div className="table-scroll">
                <table>
                  <thead>
                    <tr>
                      <th>Tenant</th>
                      <th>Rental space</th>
                      <th>Monthly Rent</th>
                      <th>Start Date</th>
                      <th>End Date</th>
                      <th>Status</th>
                      {!canManage && <th>Review</th>}
                    </tr>
                  </thead>
                  <tbody>
                    {pastLeases.map((lease) => (
                      <tr key={lease.id}>
                        <td>
                          <strong>{lease.tenant?.name || 'Tenant'}</strong>
                          <small className="cell-sub">{lease.tenant?.email}</small>
                        </td>
                        <td>
                          {lease.room?.room_number ? formatSpaceIdentifier(lease.room.room_number) : 'Room'} · {lease.room?.title}
                        </td>
                        <td>{formatMoney(lease.monthly_rent)}</td>
                        <td>{lease.start_date}</td>
                        <td>{lease.end_date || 'Terminated'}</td>
                        <td>
                          <StatusBadge status={lease.status} />
                        </td>
                        {!canManage && <td>{lease.status === 'ended' && <button type="button" className="button secondary sm" onClick={() => onNavigate?.('rooms', { reviewRoomId: lease.room_id })}>Review listing</button>}</td>}
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </Panel>
        </>
      )}

      {/* Record / Edit Lease Modal */}
      <Modal
        isOpen={isModalOpen}
        onClose={() => setIsModalOpen(false)}
        title={editingLease ? `Edit Lease — ${editingLease.room?.room_number ? formatSpaceIdentifier(editingLease.room.room_number) : 'Rental space'}` : 'Record New Lease'}
        maxWidth="600px"
      >
        <form className="form-grid" onSubmit={handleSaveLease}>
          {editingLease ? (
            <>
              <Field label="Tenant">
                <input
                  type="text"
                  value={`${editingLease.tenant?.name || 'Tenant'} (${editingLease.tenant?.email || ''})`}
                  disabled
                />
              </Field>

              <Field label="Room">
                <input
                  type="text"
                  value={`${editingLease.room?.room_number ? formatSpaceIdentifier(editingLease.room.room_number) : 'Room'} · ${editingLease.room?.title}`}
                  disabled
                />
              </Field>
            </>
          ) : (
            <>
              <Field label="Tenant" required hint="Select an active registered tenant">
                <select
                  value={selectedTenantId}
                  onChange={(e) => setSelectedTenantId(e.target.value)}
                  required
                >
                  <option value="" disabled>
                    -- Select a Tenant --
                  </option>
                  {tenants.map((t) => (
                    <option key={t.id} value={t.id}>
                      {t.name} ({t.email})
                    </option>
                  ))}
                </select>
              </Field>

              <Field label="Available Room" required hint="Only rooms currently 'available' are listed">
                <select
                  value={selectedRoomId}
                  onChange={(e) => {
                    setSelectedRoomId(e.target.value);
                    const selected = availableRooms.find((r) => String(r.id) === e.target.value);
                    if (selected && !rentOverride) {
                      setRentOverride(String(selected.price));
                    }
                  }}
                  required
                >
                  <option value="" disabled>
                    -- Select an Available Room --
                  </option>
                  {availableRooms.map((r) => (
                    <option key={r.id} value={r.id}>
                      {r.room_number ? formatSpaceIdentifier(r.room_number) : 'Room'} · {r.title} ({formatMoney(r.price)}/mo)
                    </option>
                  ))}
                </select>
              </Field>
            </>
          )}

          <Field label="Lease Start Date" required>
            <input
              type="date"
              value={startDate}
              onChange={(e) => setStartDate(e.target.value)}
              required
            />
          </Field>

          <Field label="Lease End Date (optional)" hint="Leave blank for open-ended / month-to-month">
            <input
              type="date"
              value={endDate}
              onChange={(e) => setEndDate(e.target.value)}
            />
          </Field>

          <Field
            label="Monthly Rent (₱)"
            hint={editingLease ? 'Update the agreed monthly rent' : 'Leave blank to use the standard room price'}
          >
            <input
              type="number"
              min="0.01"
              step="0.01"
              value={rentOverride}
              onChange={(e) => setRentOverride(e.target.value)}
              placeholder="e.g. 5000.00"
            />
          </Field>

          <div className="form-actions">
            <button
              type="submit"
              className="button primary"
              disabled={isSaving || (!editingLease && (!tenants.length || !availableRooms.length))}
            >
              {isSaving ? 'Saving…' : editingLease ? 'Update Lease' : 'Create & Activate Lease'}
            </button>
            <button
              type="button"
              className="button secondary"
              onClick={() => setIsModalOpen(false)}
            >
              Cancel
            </button>
          </div>

          {!editingLease && !availableRooms.length && (
            <p className="notice notice-warning">
              ⚠️ There are no rooms marked as 'Available'. Please add or adjust room status first.
            </p>
          )}
        </form>
      </Modal>
      <Modal isOpen={Boolean(endingLease)} onClose={() => { if (!isEnding) setEndingLease(null); }} title="End Lease" maxWidth="620px">
        {endingLease && <form className="form-grid" onSubmit={saveLeaseEnd}>
          <p className="muted">End the rental for {endingLease.tenant?.name || 'this tenant'} in {endingLease.room?.title || (endingLease.room?.room_number ? formatSpaceIdentifier(endingLease.room.room_number) : 'this room')}? This action releases the room and records today as the end date if the contract has not already ended.</p>
          <Field label="Damage charge (PHP)"><input type="number" min="0" step="0.01" value={damageAmount} onChange={(e) => setDamageAmount(e.target.value)} /></Field>
          <Field label="Damage description"><input value={damageDescription} onChange={(e) => setDamageDescription(e.target.value)} maxLength={180} placeholder="Optional room damage details" /></Field>
          <p className="muted">Any optional damage charge is added to the tenant?s billing record. Maintenance requests remain available separately.</p>
          <div className="form-actions"><button type="submit" className="button danger-outline" disabled={isEnding}>{isEnding ? 'Ending?' : 'Confirm End Lease'}</button><button type="button" className="button secondary" onClick={() => setEndingLease(null)} disabled={isEnding}>Cancel</button></div>
        </form>}
      </Modal>
    </div>
  );
};

