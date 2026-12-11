/**
 * The centre of the box containing every active touch, or null when the gesture is not active.
 *
 * GTK walks the gesture's last event to find it, and with no sequence in flight that event is
 * NULL - `gdk_event_get_event_type()` then CRITICALs before the call answers false. Asking the
 * gesture whether it is active first keeps GTK out of it; the answer is the same null.
 */
if (gtk_gesture_is_active(self) == FALSE) RETURN_NULL();
