execute dropni 'mcp_tool_get_user_context'
GO
CREATE PROCEDURE mcp_tool_get_user_context
AS
BEGIN
	SET NOCOUNT ON;

	SELECT
		s.user_login,
		ru.fname                          AS first_name,
		ru.lname                          AS last_name,
		CONVERT(VARCHAR(40), s.organization_uuid) AS UUID,
		o.[name]                          AS organization_name,
		r.[name]                          AS review_name,
		r.[language],
		s.client_ip
	FROM dbo.dbsession AS s
	INNER JOIN dbo.ramses_user AS ru
		ON ru.ramses_user = s.ramses_user
	INNER JOIN dbo.organization AS o
		ON o.organization = s.organization
	LEFT OUTER JOIN dbo.crr_review AS r
		ON r.crr_review = s.crr_review
	WHERE s.spid = @@SPID;
END;
GO