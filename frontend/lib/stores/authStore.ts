import { create } from 'zustand'
import type { User } from '../types'

interface AuthState {
  user: User | null
  isAdmin: boolean
  setUser: (u: User | null) => void
  clear: () => void
}

export const useAuthStore = create<AuthState>((set) => ({
  user: null,
  isAdmin: false,
  setUser: (user) => set({ user, isAdmin: !!(user?.is_admin || user?.roles?.some?.((r: { name: string }) => r.name === 'super-admin' || r.name === 'admin')) }),
  clear: () => set({ user: null, isAdmin: false }),
}))
