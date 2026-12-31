import * as React from "react"

import { cn } from "@/lib/utils"

function blurOnWheel(event: React.WheelEvent<HTMLInputElement>): void {
  event.currentTarget.blur()
}

/** Light green Choose File button used by every type="file" Input. */
export const fileInputHighlightClassName =
  "file:mr-2 file:cursor-pointer file:appearance-none file:rounded-md file:border-0 file:bg-emerald-100 file:px-2.5 file:font-semibold file:text-emerald-800 hover:file:bg-emerald-200"

function Input({
  className,
  type,
  onWheel,
  ...props
}: React.ComponentProps<"input">) {
  const resolvedOnWheel =
    type === "number"
      ? (event: React.WheelEvent<HTMLInputElement>) => {
          blurOnWheel(event)
          onWheel?.(event)
        }
      : onWheel

  return (
    <input
      type={type}
      data-slot="input"
      onWheel={resolvedOnWheel}
      className={cn(
        "border-input file:text-foreground placeholder:text-muted-foreground selection:bg-primary selection:text-primary-foreground flex h-9 w-full min-w-0 rounded-md border bg-transparent px-3 py-1 text-base shadow-xs transition-[color,box-shadow] outline-none file:inline-flex file:h-7 file:border-0 file:bg-transparent file:text-sm file:font-medium disabled:pointer-events-none disabled:cursor-not-allowed disabled:opacity-50 md:text-sm",
        "focus-visible:border-ring focus-visible:ring-ring/50 focus-visible:ring-[3px]",
        "aria-invalid:ring-destructive/20 dark:aria-invalid:ring-destructive/40 aria-invalid:border-destructive",
        type === "number" &&
          "[appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none",
        // Native date fields need room for the value + calendar indicator.
        // Prefer DateInput for filter bars; this keeps stray type="date" usable.
        type === "date" &&
          // Native date controls need block layout + visible overflow.
          // Base `flex` / `min-w-0` clips the calendar-picker indicator.
          "block min-w-[min(14rem,100%)] shrink-0 box-border overflow-visible pe-3 [color-scheme:light] [&::-webkit-calendar-picker-indicator]:cursor-pointer [&::-webkit-calendar-picker-indicator]:opacity-100",
        type === "datetime-local" &&
          "block min-w-[min(18rem,100%)] shrink-0 box-border overflow-visible pe-3 [color-scheme:light] [&::-webkit-calendar-picker-indicator]:cursor-pointer [&::-webkit-calendar-picker-indicator]:opacity-100",
        className,
        // Keep last so every file field shows the same highlighted Choose File button.
        type === "file" && fileInputHighlightClassName,
        // Keep last so callers cannot clip date fields with narrow widths.
        type === "date" &&
          "block min-w-[min(14rem,100%)] max-w-full overflow-visible",
        type === "datetime-local" &&
          "block min-w-[min(18rem,100%)] max-w-full overflow-visible",
      )}
      {...props}
    />
  )
}

export { Input }
