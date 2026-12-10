# My Group roster privacy notice

The owner updates the existing published Privacy pages in English and Vietnamese before releasing #394. The draft seeds in `plugins/jlife-challenges/data/help-pages.json` do not update already-published pages.

In each language, insert the paragraph below immediately after the paragraph describing private journals and reflection sharing, under **Your journal and your group** or **Nhật ký của bạn và nhóm của bạn**. Copy the paragraph as written after the owner and Vietnamese language lead approve it.

**English**

The member count in My Group includes all active members. You can see eligible members’ first names after agreeing to roster visibility or sharing a named reflection or reply in that group. A group starter’s role appears only with an explicit agreement. An existing visible named contribution also qualifies, and eligibility continues if you later remove the contribution. Use the roster controls to agree or withdraw for one group or all your groups on this site. Withdrawal hides your name and blocks your access to names in that roster. It leaves existing posts and replies as shared. Where guardian permission is required, a young member can appear in the roster and see names there only while that permission covers the roster.

**Tiếng Việt**

Số thành viên trong Nhóm của tôi bao gồm tất cả thành viên đang tham gia. Bạn có thể xem tên gọi của các thành viên đủ điều kiện sau khi đồng ý hiển thị tên trong danh sách hoặc chia sẻ một bài suy ngẫm hay lời phản hồi có tên trong nhóm đó. Vai trò người lập nhóm chỉ hiển thị khi người đó đã đồng ý rõ ràng. Bài viết có tên hiện đang hiển thị cũng được tính. Quyền hiển thị tên vẫn còn nếu sau đó bạn gỡ bài viết. Trong danh sách nhóm, bạn có thể đồng ý hoặc rút lại quyền hiển thị tên cho một nhóm hoặc tất cả các nhóm của bạn trên trang này. Khi rút lại, tên của bạn sẽ ẩn và bạn không xem được tên trong danh sách đó. Các bài viết và lời phản hồi đã chia sẻ vẫn giữ nguyên. Ở nơi cần sự đồng ý của người giám hộ, thành viên chưa thành niên chỉ được hiển thị tên và xem tên trong danh sách nhóm khi sự đồng ý đó còn hiệu lực và bao gồm danh sách nhóm.

- [ ] Preview the existing English and Vietnamese pages in wp-admin and confirm the roster paragraph is separate from reflection attribution.
- [ ] On the authorized release, publish both edits before reopening and verify that each language’s Privacy link leads to the matching page.
- [ ] With the site closed, run `wp jlife group seed-roster <campaign-id>` for each campaign whose groups participants can use. If Practice groups have already carried forward, seed the source Practice campaign as well. Keep the site closed if the command reports a failure. Rerunning only adds missing participation records and preserves all withdrawals.
