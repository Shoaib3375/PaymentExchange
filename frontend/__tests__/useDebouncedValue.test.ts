import { renderHook, act } from '@testing-library/react'
import { useDebouncedValue } from '@/lib/hooks/useDebouncedValue'

jest.useFakeTimers()

describe('useDebouncedValue', () => {
  it('returns initial value immediately', () => {
    const { result } = renderHook(() => useDebouncedValue('hello'))
    expect(result.current).toBe('hello')
  })

  it('does not update before delay elapses', () => {
    const { result, rerender } = renderHook(({ v }) => useDebouncedValue(v, 300), {
      initialProps: { v: 'a' },
    })
    rerender({ v: 'b' })
    act(() => { jest.advanceTimersByTime(100) })
    expect(result.current).toBe('a')
  })

  it('updates after delay elapses', () => {
    const { result, rerender } = renderHook(({ v }) => useDebouncedValue(v, 300), {
      initialProps: { v: 'a' },
    })
    rerender({ v: 'b' })
    act(() => { jest.advanceTimersByTime(300) })
    expect(result.current).toBe('b')
  })

  it('resets timer on rapid changes', () => {
    const { result, rerender } = renderHook(({ v }) => useDebouncedValue(v, 300), {
      initialProps: { v: 'a' },
    })
    rerender({ v: 'b' })
    act(() => { jest.advanceTimersByTime(200) })
    rerender({ v: 'c' })
    act(() => { jest.advanceTimersByTime(200) })
    expect(result.current).toBe('a')
    act(() => { jest.advanceTimersByTime(100) })
    expect(result.current).toBe('c')
  })

  it('uses default delay of 300ms', () => {
    const { result, rerender } = renderHook(({ v }) => useDebouncedValue(v), {
      initialProps: { v: 'x' },
    })
    rerender({ v: 'y' })
    act(() => { jest.advanceTimersByTime(299) })
    expect(result.current).toBe('x')
    act(() => { jest.advanceTimersByTime(1) })
    expect(result.current).toBe('y')
  })
})
