import { useAuthStore } from '@/lib/stores/authStore'
import type { User } from '@/lib/types'

const baseUser: User = {
  id: 1, name: 'Alice', username: 'alice', email: 'alice@example.com',
  phone: '+1234567890', kyc_status: 'None', tier: 1,
  two_factor_enabled: false, created_at: '2024-01-01', email_verified_at: null,
}

beforeEach(() => useAuthStore.setState({ user: null, isAdmin: false }))

describe('authStore', () => {
  it('starts with no user', () => {
    const { user, isAdmin } = useAuthStore.getState()
    expect(user).toBeNull()
    expect(isAdmin).toBe(false)
  })

  it('setUser stores user and sets isAdmin false for regular user', () => {
    useAuthStore.getState().setUser(baseUser)
    const { user, isAdmin } = useAuthStore.getState()
    expect(user).toEqual(baseUser)
    expect(isAdmin).toBe(false)
  })

  it('setUser sets isAdmin true when is_admin flag is set', () => {
    useAuthStore.getState().setUser({ ...baseUser, is_admin: true })
    expect(useAuthStore.getState().isAdmin).toBe(true)
  })

  it('setUser sets isAdmin true for admin role', () => {
    useAuthStore.getState().setUser({ ...baseUser, roles: [{ name: 'admin' }] })
    expect(useAuthStore.getState().isAdmin).toBe(true)
  })

  it('setUser sets isAdmin true for super-admin role', () => {
    useAuthStore.getState().setUser({ ...baseUser, roles: [{ name: 'super-admin' }] })
    expect(useAuthStore.getState().isAdmin).toBe(true)
  })

  it('clear resets state', () => {
    useAuthStore.getState().setUser({ ...baseUser, is_admin: true })
    useAuthStore.getState().clear()
    const { user, isAdmin } = useAuthStore.getState()
    expect(user).toBeNull()
    expect(isAdmin).toBe(false)
  })

  it('setUser(null) clears user and isAdmin', () => {
    useAuthStore.getState().setUser(baseUser)
    useAuthStore.getState().setUser(null)
    expect(useAuthStore.getState().user).toBeNull()
    expect(useAuthStore.getState().isAdmin).toBe(false)
  })
})
