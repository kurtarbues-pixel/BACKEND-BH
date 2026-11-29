import React, { useCallback, useEffect, useState } from 'react';
import { api, fetchAll } from '../../api/client';
import { useAuth } from '../../context/AuthContext';
import { Lease } from '../../types';
import { Panel } from '../../components/Common/Panel';
import { Field } from '../../components/Common/Field';
import { LoadingState, EmptyState, ErrorState } from '../../components/Common/States';
import { StatusBadge } from '../../components/Common/StatusBadge';
import { formatBusinessDate } from '../../utils/date';
import { formatSpaceIdentifier } from '../../utils/roomTerminology';

type ReviewStatus = 'published' | 'hidden';
type ReportResolution = 'dismiss' | 'hide_review';
interface ReviewReport {
  id: number;
  reason: string;
  details?: string | null;
  status: 'open' | 'resolved';
  resolution?: ReportResolution | null;
  moderator_note?: string | null;
  reporter?: { name: string } | null;
  created_at: string;
}
interface Review {
  id: number;
  lease_id: number;
  rating: number;
  review: string;
  status: ReviewStatus;
  created_at: string;
  room?: { room_number: string; title: string };
  tenant?: { name: string };
  reports?: ReviewReport[];
  reports_count?: number;
}
interface Eligibility { lease: Lease; review: Review | null; }
interface Props { announce: (message: string, kind?: 'success' | 'error' | 'warning' | 'info') => void; }

const reportReasonLabel: Record<string, string> = {
  spam: 'Spam or advertising',
  abusive: 'Abusive or harassing content',
  false_information: 'False or misleading information',
  privacy: 'Personal or private information',
  other: 'Other platform rule concern',
};

export const ReviewsPage: React.FC<Props> = ({ announce }) => {
  const { user } = useAuth();
  const admin = user?.role === 'admin';
  const [eligible, setEligible] = useState<Eligibility[]>([]);
  const [reviews, setReviews] = useState<Review[]>([]);
  const [drafts, setDrafts] = useState<Record<number, { rating: number; review: string }>>({});
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [processingId, setProcessingId] = useState<number | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      if (admin) setReviews(await fetchAll<Review>('/admin/reviews'));
      else setEligible(await fetchAll<Eligibility>('/reviews/mine'));
    } catch (err: any) {
      setError(err.message || 'Could not load reviews.');
    } finally {
      setLoading(false);
    }
  }, [admin]);

  useEffect(() => { void load(); }, [load]);

  const submit = async (event: React.FormEvent, row: Eligibility) => {
    event.preventDefault();
    const draft = drafts[row.lease.id];
    if (!draft) return;
    setProcessingId(row.lease.id);
    try {
      await api(`/leases/${row.lease.id}/reviews`, { method: 'POST', body: draft });
      announce('Your review is published on the room listing.');
      await load();
    } catch (err: any) {
      announce(err.message || 'Could not submit review.', 'error');
    } finally {
      setProcessingId(null);
    }
  };

  const updateVisibility = async (review: Review) => {
    const status: ReviewStatus = review.status === 'published' ? 'hidden' : 'published';
    setProcessingId(review.id);
    try {
      await api(`/admin/reviews/${review.id}`, { method: 'PATCH', body: { status } });
      announce(status === 'hidden' ? 'Review hidden from room listings.' : 'Review published on room listings.');
      await load();
    } catch (err: any) {
      announce(err.message || 'Could not update review visibility.', 'error');
    } finally {
      setProcessingId(null);
    }
  };

  const resolveReport = async (report: ReviewReport, resolution: ReportResolution) => {
    setProcessingId(report.id);
    try {
      await api(`/admin/review-reports/${report.id}`, { method: 'PATCH', body: { resolution } });
      announce(resolution === 'hide_review' ? 'Report reviewed and the review hidden.' : 'Report dismissed. The review remains unchanged.');
      await load();
    } catch (err: any) {
      announce(err.message || 'Could not resolve this report.', 'error');
    } finally {
      setProcessingId(null);
    }
  };

  return <div className="feature-page">
    <div className="welcome-block"><div>
      <h2>{admin ? 'Review reports & moderation' : 'Ratings & reviews'}</h2>
      <p className="muted">{admin ? 'Investigate reports and hide reviews that violate platform rules.' : 'Share feedback after your rental period has ended. Reviews are published immediately.'}</p>
    </div></div>
    <Panel title={admin ? 'Published and hidden reviews' : 'Your rentals'} description={admin ? 'Reported reviews remain visible here for investigation. Hidden reviews are preserved in the review history.' : 'One review is allowed per completed rental.'}>
      {loading ? <LoadingState /> : error ? <ErrorState error={error} retry={() => void load()} /> : admin ? reviews.length ? <div className="review-list">
        {reviews.map((review) => <article className="review-card" key={review.id}>
          <div className="review-card-head"><div><h3>{review.room?.room_number ? formatSpaceIdentifier(review.room.room_number) : 'Room'} · {review.room?.title}</h3><p className="muted">{review.tenant?.name} · {formatBusinessDate(review.created_at)}</p></div><StatusBadge status={review.status} /></div>
          <div className="review-stars" aria-label={`${review.rating} out of 5 stars`}>{'★'.repeat(review.rating)}{'☆'.repeat(5 - review.rating)}</div>
          <p>{review.review}</p>
          {(review.reports || []).length > 0 && <section className="review-report-list" aria-label="Reports for this review">
            <h4>Reports ({review.reports_count || review.reports?.length})</h4>
            {review.reports?.map((report) => <div className="review-report-item" key={report.id}>
              <div><strong>{reportReasonLabel[report.reason] || report.reason}</strong><small>{report.reporter?.name || 'Former account'} · {formatBusinessDate(report.created_at)} · {report.status === 'open' ? 'Open' : `Resolved: ${report.resolution === 'hide_review' ? 'review hidden' : 'dismissed'}`}</small></div>
              {report.details && <p>{report.details}</p>}
              {report.moderator_note && <p className="muted">Admin note: {report.moderator_note}</p>}
              {report.status === 'open' && <div className="actions-cluster">
                <button type="button" className="button secondary sm" disabled={processingId === report.id} onClick={() => void resolveReport(report, 'dismiss')}>Dismiss report</button>
                <button type="button" className="button danger-outline sm" disabled={processingId === report.id} onClick={() => void resolveReport(report, 'hide_review')}>Hide review &amp; resolve</button>
              </div>}
            </div>)}
          </section>}
          <div className="actions-cluster"><button type="button" className={`button ${review.status === 'published' ? 'danger-outline' : 'primary'} sm`} disabled={processingId === review.id} onClick={() => void updateVisibility(review)}>
            {processingId === review.id ? 'Saving…' : review.status === 'published' ? 'Hide review' : 'Publish review'}
          </button></div>
        </article>)}
      </div> : <EmptyState message="No reviews or reports have been submitted." /> : eligible.length ? <div className="review-list">
        {eligible.map((row) => {
          const { lease, review } = row;
          const isProcessing = processingId === lease.id;
          return <article className="review-card" key={lease.id}>
            <h3>{lease.room?.room_number ? formatSpaceIdentifier(lease.room.room_number) : 'Room'} · {lease.room?.title}</h3>
            <p className="muted">Lease {formatBusinessDate(lease.start_date)} to {lease.end_date ? formatBusinessDate(lease.end_date) : 'ongoing'} · {lease.status}</p>
            {review ? <>
              <div className="review-stars" aria-label={`${review.rating} out of 5 stars`}>{'★'.repeat(review.rating)}{'☆'.repeat(5 - review.rating)}</div>
              <p>{review.review}</p>
              <StatusBadge status={review.status} />
            </> : lease.status !== 'ended' ? <p className="muted">You can submit a review after this rental period has ended.</p> : <form className="review-form" onSubmit={(event) => void submit(event, row)}>
              <Field label="Rating" required><select value={drafts[lease.id]?.rating || ''} onChange={(event) => setDrafts((old) => ({ ...old, [lease.id]: { rating: Number(event.target.value), review: old[lease.id]?.review || '' } }))} required>
                <option value="">Choose a rating</option>{[5, 4, 3, 2, 1].map((rating) => <option key={rating} value={rating}>{rating} star{rating === 1 ? '' : 's'}</option>)}
              </select></Field>
              <Field label="Your review" hint="At least 10 characters" required><textarea rows={4} minLength={10} maxLength={3000} value={drafts[lease.id]?.review || ''} onChange={(event) => setDrafts((old) => ({ ...old, [lease.id]: { rating: old[lease.id]?.rating || 0, review: event.target.value } }))} required /></Field>
              <button type="submit" className="button primary" disabled={isProcessing}>{isProcessing ? 'Publishing…' : 'Publish review'}</button>
            </form>}
          </article>;
        })}
      </div> : <EmptyState message="Your rental history will appear here." />}
    </Panel>
  </div>;
};
