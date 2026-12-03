@mod @mod_kupuhou
Feature: Teachers manage Kupu Hou cards in a draft and publish them
  In order to prepare vocabulary practice
  As a teacher
  I need to add cards, see what is missing and publish the draft

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Tia       | Teacher  | teacher1@example.com |
      | student1 | Sam       | Student  | student1@example.com |
    And the following "courses" exist:
      | fullname     | shortname | summary |
      | Kupu course  | KUPUC1    |         |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | KUPUC1 | editingteacher |
      | student1 | KUPUC1 | student        |
    And the following "activities" exist:
      | activity | name          | course | idnumber |
      | kupuhou  | Kupu practice | KUPUC1 | KUPU1    |
    And the following "mod_kupuhou > cards" exist:
      | activity | word  | alttext | options | correctoption |
      | KUPU1    | ngeru | A cat   | 3       | 1             |

  Scenario: A card without media cannot be published, a complete draft can
    Given I am on the "KUPU1" "Activity" page logged in as "student1"
    And I should see "This activity has no cards yet."
    And I log out
    And I am on the "KUPU1" "Activity" page logged in as "teacher1"
    And I navigate to "Manage cards" in current page administration
    And I should see "Nothing is published yet"
    And I should see "Ready"
    When I click on "Add a card" "link"
    And I set the field "Word" to "kurī"
    And I set the field "Image description" to "A dog"
    And I press "Save card"
    Then I should see "Card saved in the draft."
    And I should see "The card has no image."
    And I should see "1 card(s) need attention before the draft can be published."
    And I click on "Delete" "link" in the "kurī" "table_row"
    And I press "Continue"
    And I should see "1 card(s) deleted from the draft."
    And I click on "Publish the draft" "link"
    And I press "Publish the draft"
    And I should see "Version 1 is published."
    And I log out
    And I am on the "KUPU1" "Activity" page logged in as "student1"
    And I should see "Words to practise: 1."
