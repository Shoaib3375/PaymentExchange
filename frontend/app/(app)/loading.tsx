import { CardSkeleton } from '@/components/shared/Skeleton'

// Shown instantly during any navigation within the authenticated area while the
// target route loads (and, in dev, while it compiles on demand). The (app)
// layout — topbar + sidebar — stays mounted; only this fills the <main> area.
export default function AppLoading() {
  return (
    <>
      {/* Page header */}
      <div className="flex items-center justify-between gap-4">
        <div className="space-y-2">
          <div className="skeleton h-7 w-56" />
          <div className="skeleton h-4 w-72" />
        </div>
        <div className="skeleton h-10 w-40 rounded-md hidden sm:block" />
      </div>

      {/* Card grid */}
      <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4">
        {Array.from({ length: 6 }).map((_, i) => (
          <CardSkeleton key={i} />
        ))}
      </div>

      {/* Content panel */}
      <div className="bg-white border border-paper2 rounded-lg p-5 space-y-3">
        <div className="skeleton h-5 w-40" />
        {Array.from({ length: 5 }).map((_, i) => (
          <div key={i} className="skeleton h-10 w-full" />
        ))}
      </div>
    </>
  )
}
