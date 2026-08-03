'use client'
import { useEffect, useState } from 'react'
import { createPortal } from 'react-dom'

interface AdminDrawerProps {
  isOpen: boolean
  onClose: () => void
  title: string
  children: React.ReactNode
}

export function AdminDrawer({ isOpen, onClose, title, children }: AdminDrawerProps) {
  const [mounted, setMounted] = useState(false)

  useEffect(() => {
    setMounted(true)
  }, [])

  useEffect(() => {
    if (isOpen) {
      document.body.style.overflow = 'hidden'
    } else {
      document.body.style.overflow = ''
    }
    return () => {
      document.body.style.overflow = ''
    }
  }, [isOpen])

  if (!mounted) return null

  return createPortal(
    <>
      <div 
        className={`fixed inset-0 bg-black/40 z-40 transition-opacity duration-200 ${isOpen ? 'opacity-100' : 'opacity-0 pointer-events-none'}`} 
        onClick={onClose} 
      />
      <aside 
        className={`fixed top-0 right-0 z-50 h-full w-full sm:w-[400px] bg-white overflow-y-auto transition-transform duration-300 ease-in-out ${isOpen ? 'translate-x-0' : 'translate-x-full'}`}
      >
        <div className="sticky top-0 bg-white border-b border-paper2 px-5 py-4 flex items-center justify-between z-10">
          <p className="font-display font-semibold">{title}</p>
          <button 
            type="button"
            onClick={onClose} 
            className="w-8 h-8 rounded-md hover:bg-paper flex items-center justify-center text-muted hover:text-ink transition-colors"
          >
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8">
              <path d="M18 6L6 18M6 6l12 12"/>
            </svg>
          </button>
        </div>
        <div className="p-5 space-y-5">
          {children}
        </div>
      </aside>
    </>,
    document.body
  )
}
