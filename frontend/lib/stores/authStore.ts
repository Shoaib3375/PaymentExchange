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
  setUser: (user) => set({ user, isAdmin: false /* set from roles if needed */ }),
  clear: () => set({ user: null, isAdmin: false }),
}))
