import { api } from './client'

export type GastroReservationStatus = 'booked' | 'arrived' | 'completed' | 'cancelled'
export interface GastroReservation {
  id: number
  table_id: number
  label: string
  zone: string
  starts_at: string
  ends_at: string
  guests: number
  guest_name: string
  guest_phone: string | null
  status: GastroReservationStatus
}

export interface GastroReservationDraft {
  table_id: number
  starts_at: string
  duration_minutes: number
  guests: number
  guest_name: string
  guest_phone: string
  request_key: string
}

export interface GastroReservationPage {
  reservations: GastroReservation[]
  has_more: boolean
}

export type GastroReservationCommand = 'arrive' | 'complete' | 'cancel'
const endpoint = '/pos/gastro/reservations'
const headers = (id: number) => ({ 'X-Supplier-Id': String(id) })

export const posReservationsApi = {
  day: (id: number, day: string, page: number, signal?: AbortSignal) =>
    api.get<GastroReservationPage>(endpoint, { headers: headers(id), params: { day, page }, signal }).then(r => r.data),
  book: (id: number, data: GastroReservationDraft) =>
    api.post<GastroReservation>(endpoint, data, { headers: headers(id) }).then(r => r.data),
  command: (id: number, reservationId: number, command: GastroReservationCommand) =>
    api.post<GastroReservation>(`${endpoint}/${reservationId}/${command}`, {}, { headers: headers(id) }).then(r => r.data),
}
